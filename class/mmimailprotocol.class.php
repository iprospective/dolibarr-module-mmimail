<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailprotocol.class.php
 * \ingroup mmimail
 * \brief   Accès protocolaire IMAP (RM3326).
 *
 * Webklex expose un objet `Message` très pratique, mais qui rapatrie le message
 * ENTIER (`FETCH RFC822`) dès qu'on touche à son corps. Sur ce parc, un message
 * pèse 500 Ko en moyenne : collecter 400 000 messages reviendrait à transférer
 * 200 Go pour n'en garder que quelques centaines de Mo de texte.
 *
 * On garde donc la pile Webklex — connexion, authentification, analyse des
 * réponses et des littéraux — mais on descend au FETCH sélectif : en-têtes,
 * structure, puis la SEULE partie texte utile.
 */

// La librairie est livrée avec Dolibarr : il faut son autoload AVANT de
// déclarer la sous-classe, sinon la classe parente n'existe pas encore.
require_once DOL_DOCUMENT_ROOT.'/includes/webklex/php-imap/vendor/autoload.php';

use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;

/**
 * Protocole IMAP avec accès au FETCH générique.
 */
class MmimailProtocol extends ImapProtocol
{
	/**
	 * FETCH de n'importe quels items, sur un message ou une plage.
	 *
	 * @param  array|string $items Items IMAP (ex. ['UID', 'FLAGS', 'BODYSTRUCTURE'])
	 * @param  int|array    $from  Premier message, ou liste d'identifiants
	 * @param  int|null     $to    Dernier message (INF = jusqu'au dernier)
	 * @param  bool         $uid   true si $from/$to sont des UID
	 * @return array|string        Résultat brut du serveur
	 * @throws \Webklex\PHPIMAP\Exceptions\RuntimeException
	 */
	public function fetchItems($items, $from, $to = null, $uid = false)
	{
		return $this->fetch($items, $from, $to, $uid);
	}

	/**
	 * Récupère les BODYSTRUCTURE BRUTES, sans passer par l'analyseur de la
	 * librairie.
	 *
	 * Pourquoi : son analyseur ne referme pas les listes imbriquées. Sur un
	 * message à plusieurs parties, il rend un jeton du genre `NIL)("application"`
	 * et toute la structure est à plat. Conséquences vues en réel : la première
	 * partie prise pour une pièce jointe, un PDF enregistré en `text/plain`, et
	 * plus aucun corps retrouvé. La structure tient sur une seule ligne de
	 * réponse : on la lit telle quelle et on l'analyse nous-mêmes.
	 *
	 * @param  int[] $uids Identifiants de messages
	 * @return array       uid => chaîne brute de la structure
	 */
	public function fetchStructureRaw($uids)
	{
		$set = implode(',', array_map('intval', (array) $uids));
		if ($set === '') {
			return array();
		}

		$tag = null;
		$this->sendRequest('UID FETCH', array($set, '(UID BODYSTRUCTURE)'), $tag);

		$res = array();
		$line = '';
		while (!$this->readLine($line, $tag, true)) {
			if (!is_string($line) || strpos($line, 'FETCH') === false) {
				continue;
			}
			if (!preg_match('/UID (\d+)/', $line, $reg)) {
				continue;
			}
			$uid = (int) $reg[1];
			$pos = stripos($line, 'BODYSTRUCTURE ');
			if ($pos === false) {
				continue;
			}
			$structure = self::extractBalanced(substr($line, $pos + strlen('BODYSTRUCTURE ')));
			if ($structure !== '') {
				$res[$uid] = $structure;
			}
		}

		return $res;
	}

	/**
	 * Extrait la première liste parenthésée équilibrée d'une chaîne, en
	 * ignorant les parenthèses qui se trouvent à l'intérieur d'une chaîne
	 * entre guillemets — un nom de fichier peut en contenir.
	 *
	 * @param  string $text Texte commençant par « ( »
	 * @return string       Liste complète, guillemets extérieurs compris
	 */
	public static function extractBalanced($text)
	{
		$text = ltrim((string) $text);
		if ($text === '' || $text[0] !== '(') {
			return '';
		}

		$depth = 0;
		$inquote = false;
		$len = strlen($text);
		for ($i = 0; $i < $len; $i++) {
			$c = $text[$i];
			if ($inquote) {
				if ($c === '\\') {
					$i++; // caractère échappé
				} elseif ($c === '"') {
					$inquote = false;
				}
				continue;
			}
			if ($c === '"') {
				$inquote = true;
			} elseif ($c === '(') {
				$depth++;
			} elseif ($c === ')') {
				$depth--;
				if ($depth === 0) {
					return substr($text, 0, $i + 1);
				}
			}
		}

		return '';
	}
}
