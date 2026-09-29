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
}
