<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailparser.class.php
 * \ingroup mmimail
 * \brief   Transformation d'un message brut en données exploitables : en-têtes,
 *          texte nettoyé, métadonnées des pièces jointes (RM3327).
 *
 * Ce que cette classe NE fait pas : ouvrir une connexion, écrire en base, ni
 * toucher au contenu des pièces jointes. Elle ne manipule que des chaînes, ce
 * qui la rend testable sur un jeu de messages de référence.
 */

/**
 * Analyseur de messages.
 */
class MmimailParser
{
	/** @var string Marqueur ajouté quand le texte a été coupé */
	const TRUNCATION_MARK = "\n[…] message tronqué";

	/**
	 * Motifs de début de citation. Le texte conservé s'arrête au premier
	 * rencontré : au-delà, c'est la conversation précédente, déjà indexée avec
	 * ses propres messages. La recopier gonfle la base et pollue la recherche.
	 *
	 * @var string[]
	 */
	public static $quote_patterns = array(
		// « Le 12 mars 2026 à 10:32, Jean Dupont <j@x.fr> a écrit : »
		// L'accent de « écrit » saute quand le message a été mal décodé en
		// chemin : le motif l'accepte aussi sans, sinon la citation reste.
		'/^\s*Le\s.{0,160}?\sa\s+(écrit|ecrit)\s*:\s*$/miu',
		'/^\s*On\s.{0,160}?\swrote\s*:\s*$/miu',
		// Séparateurs explicites des clients de messagerie
		'/^\s*-{2,}\s*Message d\'origine\s*-{2,}\s*$/mu',
		'/^\s*-{2,}\s*Original Message\s*-{2,}\s*$/mu',
		'/^\s*-{2,}\s*Message transféré\s*-{2,}\s*$/mu',
		'/^\s*-{2,}\s*Forwarded message\s*-{2,}\s*$/mu',
		// En-tête recopié par Outlook, en français comme en anglais
		'/^\s*De\s*:\s.+$\R\s*(Envoyé|Date)\s*:\s/mu',
		'/^\s*From\s*:\s.+$\R\s*Sent\s*:\s/mu',
		// Longue ligne de soulignement insérée par Outlook avant la citation
		'/^_{10,}\s*$/mu',
	);

	/**
	 * Analyse un bloc d'en-têtes brut.
	 *
	 * @param  string $rawHeader En-têtes RFC 5322
	 * @return array             message_id, date (timestamp), subject, from,
	 *                           from_name, to[], cc[], bcc[], in_reply_to,
	 *                           references[], thread_key, is_bulk
	 */
	public function parseHeaders($rawHeader)
	{
		$h = self::foldHeaders($rawHeader);

		$messageid = trim((string) self::headerValue($h, 'message-id'), " \t<>");
		$references = array();
		foreach (preg_split('/\s+/', (string) self::headerValue($h, 'references')) as $ref) {
			$ref = trim($ref, " \t<>");
			if ($ref !== '') {
				$references[] = $ref;
			}
		}
		$inreplyto = trim((string) self::headerValue($h, 'in-reply-to'), " \t<>");

		$from = self::parseAddressList(self::headerValue($h, 'from'));
		$date = self::headerValue($h, 'date');

		// Le fil se rattache à la RACINE de la conversation : la première
		// référence si elle existe, sinon la réponse directe, sinon soi-même.
		$thread = $messageid;
		if (!empty($references)) {
			$thread = $references[0];
		} elseif ($inreplyto !== '') {
			$thread = $inreplyto;
		}

		return array(
			'message_id'  => $messageid,
			'date'        => $date ? self::parseDate($date) : 0,
			'subject'     => self::decodeMimeHeader(self::headerValue($h, 'subject')),
			'from'        => isset($from[0]['email']) ? $from[0]['email'] : '',
			'from_name'   => isset($from[0]['name']) ? $from[0]['name'] : '',
			'to'          => self::parseAddressList(self::headerValue($h, 'to')),
			'cc'          => self::parseAddressList(self::headerValue($h, 'cc')),
			'bcc'         => self::parseAddressList(self::headerValue($h, 'bcc')),
			'in_reply_to' => $inreplyto,
			'references'  => $references,
			'thread_key'  => $thread,
			'is_bulk'     => self::looksLikeBulk($h),
			// Dolibarr pose le trackid dans le Message-ID, et aussi dans un
			// en-tête dédié selon le mode d'envoi : on lit les deux.
			'trackid'     => self::extractTrackid($h, $messageid),
		);
	}

	/**
	 * Trackid du message : l'en-tête dédié s'il existe, sinon celui glissé dans
	 * le Message-ID par Dolibarr.
	 *
	 * @param  array  $headers   En-têtes repliés
	 * @param  string $messageid Identifiant du message
	 * @return string            Trackid, ou chaîne vide
	 */
	public static function extractTrackid($headers, $messageid)
	{
		$fromHeader = self::headerValue($headers, 'x-dolibarr-trackid');
		if ($fromHeader !== '') {
			// Forme « pro44283@hôte » : on ne garde que la partie utile.
			$fromHeader = preg_replace('/@.*$/', '', trim($fromHeader));
			if (preg_match('/^[A-Za-z]+\d+$/', $fromHeader)) {
				return $fromHeader;
			}
		}

		require_once dirname(__FILE__).'/mmimailtrackid.class.php';

		return MmimailTrackid::fromMessageId($messageid);
	}

	/**
	 * Replie les en-têtes multi-lignes et les indexe en minuscules.
	 * Un en-tête présent plusieurs fois (Received…) garde toutes ses valeurs.
	 *
	 * @param  string $rawHeader En-têtes bruts
	 * @return array             nom en minuscules => valeur|valeurs
	 */
	public static function foldHeaders($rawHeader)
	{
		$lines = preg_split('/\R/', (string) $rawHeader);
		$headers = array();
		$current = null;
		foreach ($lines as $line) {
			if ($line === '') {
				break; // fin des en-têtes
			}
			if (preg_match('/^[ \t]/', $line) && $current !== null) {
				$headers[$current][count($headers[$current]) - 1] .= ' '.trim($line);
				continue;
			}
			if (preg_match('/^([A-Za-z0-9\-_]+)\s*:\s?(.*)$/', $line, $reg)) {
				$current = dol_strtolower($reg[1]);
				if (!isset($headers[$current])) {
					$headers[$current] = array();
				}
				$headers[$current][] = $reg[2];
			}
		}

		return $headers;
	}

	/**
	 * Première valeur d'un en-tête.
	 *
	 * @param  array  $headers En-têtes repliés
	 * @param  string $name    Nom en minuscules
	 * @return string
	 */
	public static function headerValue($headers, $name)
	{
		return isset($headers[$name][0]) ? trim($headers[$name][0]) : '';
	}

	/**
	 * Message de diffusion (newsletter, notification automatique) ?
	 * Sert à exclure ces messages des rattachements, pas de la collecte.
	 *
	 * @param  array $headers En-têtes repliés
	 * @return bool
	 */
	public static function looksLikeBulk($headers)
	{
		if (isset($headers['list-unsubscribe']) || isset($headers['list-id'])) {
			return true;
		}
		$precedence = dol_strtolower(self::headerValue($headers, 'precedence'));
		if (in_array($precedence, array('bulk', 'list', 'junk'), true)) {
			return true;
		}
		$auto = dol_strtolower(self::headerValue($headers, 'auto-submitted'));

		return ($auto !== '' && $auto !== 'no');
	}

	/**
	 * Découpe une liste d'adresses en respectant les guillemets et les
	 * parenthèses : « "Dupont, Jean" <j@x.fr>, marie@y.fr » fait DEUX adresses,
	 * pas trois.
	 *
	 * @param  string $raw Valeur brute d'un en-tête d'adresses
	 * @return array       Liste de ['email' => ..., 'name' => ...]
	 */
	public static function parseAddressList($raw)
	{
		$raw = (string) $raw;
		if (trim($raw) === '') {
			return array();
		}

		$items = array();
		$buffer = '';
		$inquote = false;
		$depth = 0;
		$len = strlen($raw);
		for ($i = 0; $i < $len; $i++) {
			$c = $raw[$i];
			if ($c === '"' && ($i === 0 || $raw[$i - 1] !== '\\')) {
				$inquote = !$inquote;
			} elseif (!$inquote && ($c === '(' || $c === '<')) {
				$depth++;
			} elseif (!$inquote && ($c === ')' || $c === '>')) {
				$depth = max(0, $depth - 1);
			} elseif ($c === ',' && !$inquote && $depth === 0) {
				$items[] = $buffer;
				$buffer = '';
				continue;
			}
			$buffer .= $c;
		}
		$items[] = $buffer;

		$res = array();
		foreach ($items as $item) {
			$one = self::parseAddress($item);
			if ($one !== null) {
				$res[] = $one;
			}
		}

		return $res;
	}

	/**
	 * Analyse une adresse unique, avec ou sans nom affiché.
	 *
	 * @param  string $raw Fragment « Nom <email> » ou « email »
	 * @return array|null  ['email' => ..., 'name' => ...] ou null si inexploitable
	 */
	public static function parseAddress($raw)
	{
		$raw = trim((string) $raw);
		if ($raw === '') {
			return null;
		}

		$name = '';
		$email = $raw;
		if (preg_match('/^(.*)<([^<>]+)>\s*$/s', $raw, $reg)) {
			$name = trim($reg[1]);
			$email = trim($reg[2]);
		}
		$name = trim(self::decodeMimeHeader($name), " \t\"'");
		$email = trim($email, " \t<>\"'");

		if (strpos($email, '@') === false) {
			return null;
		}
		// Une adresse est comparée en minuscules partout dans le module : la
		// casse de la partie locale n'a aucune valeur en pratique.
		$email = dol_strtolower($email);

		return array('email' => $email, 'name' => $name);
	}

	/**
	 * Décode un en-tête (RFC 2047) et le ramène en UTF-8 (RM4225).
	 *
	 * iconv_mime_decode() n'est plus utilisé : il suppose que le texte NON encodé
	 * est de l'ASCII et, avec ICONV_MIME_DECODE_CONTINUE_ON_ERROR, il SUPPRIME en
	 * silence tout octet au-delà — « Devis demandé » devenait « Devis demand »,
	 * « Hélène Dupré » devenait « Hlne Dupr ». Or un en-tête en 8 bits brut est
	 * légal (RFC 6532, SMTPUTF8) et courant : clients récents, scripts, relais.
	 * Le caractère ne se remplaçait pas, il disparaissait — on ne voyait même pas
	 * qu'il manquait quelque chose.
	 *
	 * Désormais chaque mot encodé (=?jeu?Q|B?texte?=) est décodé pour lui-même,
	 * et chaque segment brut passe par toUtf8() : UTF-8 valide gardé tel quel,
	 * sinon lu comme Windows-1252, le cas des vieux clients.
	 *
	 * @param  string $value En-tête brut (déplié)
	 * @return string        Texte UTF-8
	 */
	public static function decodeMimeHeader($value)
	{
		$value = (string) $value;
		if ($value === '') {
			return '';
		}

		// Pas de mot encodé : texte brut.
		if (strpos($value, '=?') === false) {
			return self::toUtf8($value);
		}

		$word = '=\?([^?\s]+)\?([QqBb])\?([^?]*)\?=';
		// RFC 2047 § 6.2 : les blancs ENTRE deux mots encodés adjacents ne
		// comptent pas — c'est ainsi qu'un long texte est coupé en plusieurs mots.
		$value = preg_replace('/('.$word.')\s+(?='.$word.')/', '$1', $value);

		$out = '';
		$pos = 0;
		if (preg_match_all('/'.$word.'/', $value, $hits, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
			foreach ($hits as $hit) {
				$start = $hit[0][1];
				$out .= self::toUtf8(substr($value, $pos, $start - $pos));
				$out .= self::decodeEncodedWord($hit[1][0], $hit[2][0], $hit[3][0]);
				$pos = $start + strlen($hit[0][0]);
			}
		}
		$out .= self::toUtf8(substr($value, $pos));

		return $out;
	}

	/**
	 * Un mot encodé RFC 2047, en UTF-8.
	 *
	 * @param  string $charset  Jeu de caractères annoncé, éventuellement suivi
	 *                          d'une langue RFC 2231 (« UTF-8*fr »)
	 * @param  string $encoding Q ou B
	 * @param  string $text     Contenu encodé
	 * @return string           Texte UTF-8
	 */
	public static function decodeEncodedWord($charset, $encoding, $text)
	{
		$charset = preg_replace('/\*.*$/', '', (string) $charset);
		if (strtoupper($encoding) === 'B') {
			$bytes = base64_decode((string) $text, false);
		} else {
			// Encodage « Q » : comme le quoted-printable, mais « _ » vaut une espace.
			$bytes = quoted_printable_decode(str_replace('_', ' ', (string) $text));
		}
		if ($bytes === false) {
			return (string) $text;
		}

		return self::toUtf8($bytes, $charset);
	}

	/**
	 * Convertit un texte en UTF-8. Un jeu de caractères inconnu ou menteur ne
	 * doit JAMAIS faire échouer la collecte : au pire on garde les octets
	 * lisibles.
	 *
	 * @param  string $text    Texte source
	 * @param  string $charset Jeu de caractères annoncé
	 * @return string          Texte UTF-8
	 */
	public static function toUtf8($text, $charset = '')
	{
		$text = (string) $text;
		if ($text === '') {
			return '';
		}
		$charset = trim(dol_strtoupper((string) $charset));
		if ($charset === '' || $charset === 'UTF-8' || $charset === 'UTF8') {
			if (self::isUtf8($text)) {
				return $text;
			}
			$charset = 'WINDOWS-1252'; // supposition la plus probable en Europe de l'Ouest
		}
		// Alias courants, mal déclarés par de vieux clients.
		$aliases = array('ISO-8859-1' => 'WINDOWS-1252', 'LATIN1' => 'WINDOWS-1252',
			'US-ASCII' => 'WINDOWS-1252', 'ANSI_X3.4-1968' => 'WINDOWS-1252', 'CP1252' => 'WINDOWS-1252');
		if (isset($aliases[$charset])) {
			$charset = $aliases[$charset];
		}

		// En PHP 8, mb_convert_encoding() LÈVE une ValueError sur un encodage
		// qu'elle ne connaît pas, et l'opérateur « @ » ne supprime pas une
		// exception — il ne masque que les avertissements. Un seul message
		// annonçant un charset exotique interrompait donc TOUTE la collecte par
		// une erreur fatale. Constaté le 2026-12-07 sur la boîte de test, avec
		// « WINDOWS-1258 » : un encodage vietnamien réel, que mbstring ne
		// connaît pas mais qu'iconv sait traiter.
		//
		// La collecte ne doit jamais s'arrêter sur un message mal étiqueté : au
		// pire on rend le texte tel quel, et il reste lisible.
		$converted = false;
		if (function_exists('mb_convert_encoding')) {
			try {
				$converted = mb_convert_encoding($text, 'UTF-8', $charset);
			} catch (Throwable $e) {
				// Encodage inconnu de mbstring : iconv prend la suite.
				$converted = false;
			}
		}
		if (($converted === false || $converted === null) && function_exists('iconv')) {
			try {
				$converted = @iconv($charset, 'UTF-8//TRANSLIT//IGNORE', $text);
			} catch (Throwable $e) {
				$converted = false;
			}
		}
		if ($converted === false || $converted === null || $converted === '') {
			return $text;
		}

		return $converted;
	}

	/**
	 * Le texte est-il de l'UTF-8 valide ?
	 *
	 * @param  string $text Texte
	 * @return bool
	 */
	public static function isUtf8($text)
	{
		if (function_exists('mb_check_encoding')) {
			return mb_check_encoding($text, 'UTF-8');
		}

		return (bool) preg_match('//u', $text);
	}

	/**
	 * Fins de ligne normalisées, espaces de fin de ligne retirés, lignes vides en
	 * cascade réduites à une (RM4285). Sert à l'enregistrement ET à l'affichage :
	 * les emails déjà enregistrés avec des fins de ligne mélangées s'affichent
	 * correctement sans réécrire la base.
	 *
	 * @param  string $text Texte
	 * @return string
	 */
	public static function normalizeText($text)
	{
		$text = str_replace(array("\r\n", "\r"), "\n", (string) $text);
		$text = preg_replace('/[ \t]+$/m', '', $text);
		$text = preg_replace('/\n{3,}/', "\n\n", $text);

		return trim($text);
	}

	/**
	 * Convertit du HTML en texte lisible : la mise en forme disparaît, la
	 * structure (paragraphes, listes, liens) reste compréhensible.
	 *
	 * @param  string $html Corps HTML
	 * @return string       Texte brut
	 */
	public function htmlToText($html)
	{
		$html = (string) $html;
		if (trim($html) === '') {
			return '';
		}

		// En HTML, un retour à la ligne du SOURCE n'est qu'un espace : seuls les
		// <br> et les fins de bloc font des sauts. Le garder doublait chaque saut
		// (« <br>\r\n » → deux lignes) : 73 397 emails repris de l'agenda (RM4285).
		// Le contenu d'un <pre> garde ses retours à la ligne.
		if (preg_match('#<[a-z!/][^>]*>#i', $html)) {
			$parts = preg_split('#(<pre\b[^>]*>.*?</pre>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
			foreach ($parts as $i => $part) {
				if (preg_match('#^<pre\b#i', $part)) {
					// Un bloc préformaté commence et finit sur sa propre ligne.
					$parts[$i] = "<br>".$part."<br>";
					continue;
				}
				$part = preg_replace('/\r\n|\r|\n/', ' ', $part);
				// Les espaces autour d'une balise qui fait un saut ne sont pas du
				// texte : sans cela, chaque ligne commençait par un espace.
				$parts[$i] = preg_replace('#[ \t]*(</?(?:br|p|div|tr|li|h[1-6]|ul|ol|table)\b[^>]*>)[ \t]*#i', '$1', $part);
			}
			$html = implode('', $parts);
		}

		// Ce qui ne se lit pas part en premier, contenu compris.
		$html = preg_replace('#<(script|style|head)\b[^>]*>.*?</\1>#is', ' ', $html);
		$html = preg_replace('#<!--.*?-->#s', ' ', $html);

		// Un lien garde son adresse quand elle apporte quelque chose : c'est
		// souvent la seule information utile d'un message promotionnel.
		$html = preg_replace_callback('#<a\b[^>]*href\s*=\s*["\']([^"\']+)["\'][^>]*>(.*?)</a>#is', function ($m) {
			$label = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			$href = trim($m[1]);
			if ($label === '' || $label === $href || strpos($href, 'mailto:') === 0) {
				return ' '.$href.' ';
			}
			return ' '.$label.' ('.$href.') ';
		}, $html);

		// Les balises de bloc deviennent des sauts de ligne, les cellules des espaces.
		// Une fin de paragraphe ou de titre laisse une ligne vide ; un <br>, une fin
		// de bloc ou de ligne de tableau, un simple saut (RM4285).
		$html = preg_replace('#</(p|h[1-6])\b[^>]*>#i', "\n\n", $html);
		$html = preg_replace('#<(br|/div|/tr|/li)\b[^>]*>#i', "\n", $html);
		$html = preg_replace('#<li\b[^>]*>#i', "\n- ", $html);
		$html = preg_replace('#</t[dh]>#i', "\t", $html);

		$text = strip_tags($html);
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = str_replace("\xc2\xa0", ' ', $text); // espace insécable

		return $text;
	}

	/**
	 * Retire la conversation citée.
	 *
	 * @param  string $text Texte brut
	 * @return string       Texte sans citation
	 */
	public function stripQuotes($text)
	{
		$text = (string) $text;
		$cut = strlen($text);

		foreach (self::$quote_patterns as $pattern) {
			if (preg_match($pattern, $text, $reg, PREG_OFFSET_CAPTURE)) {
				$cut = min($cut, (int) $reg[0][1]);
			}
		}

		// Bloc final de lignes préfixées « > » : on remonte tant que les lignes
		// sont citées ou vides, pour ne pas laisser un moignon de citation.
		$lines = preg_split('/\R/', substr($text, 0, $cut));
		$i = count($lines) - 1;
		$sawQuote = false;
		while ($i >= 0) {
			$line = trim($lines[$i]);
			if ($line === '') {
				$i--;
				continue;
			}
			if (strpos($line, '>') === 0) {
				$sawQuote = true;
				$i--;
				continue;
			}
			break;
		}
		if ($sawQuote) {
			$lines = array_slice($lines, 0, $i + 1);
		}

		return rtrim(implode("\n", $lines));
	}

	/**
	 * Retire la signature séparée par la ligne « -- » (RFC 3676).
	 * Une « signature » de plus de 15 lignes n'en est pas une : on ne coupe pas.
	 *
	 * @param  string $text Texte brut
	 * @return string       Texte sans signature
	 */
	public function stripSignature($text)
	{
		$lines = preg_split('/\R/', (string) $text);
		for ($i = 0; $i < count($lines); $i++) {
			if (preg_match('/^--\s?$/', $lines[$i])) {
				if ((count($lines) - $i - 1) <= 15) {
					return rtrim(implode("\n", array_slice($lines, 0, $i)));
				}
			}
		}

		return rtrim((string) $text);
	}

	/**
	 * Normalise et plafonne le texte conservé.
	 *
	 * @param  string $text     Texte nettoyé
	 * @param  int    $maxBytes Plafond en octets (0 = celui de la configuration)
	 * @return array            ['text' => string, 'truncated' => bool]
	 */
	public function finalize($text, $maxBytes = 0)
	{
		$maxBytes = (int) ($maxBytes ?: getDolGlobalInt('MMIMAIL_BODY_MAX_BYTES', 65536));

		$text = self::normalizeText($text);

		$truncated = false;
		if ($maxBytes > 0 && strlen($text) > $maxBytes) {
			$text = substr($text, 0, $maxBytes);
			// Ne jamais couper au milieu d'un caractère UTF-8.
			while ($text !== '' && !self::isUtf8($text)) {
				$text = substr($text, 0, -1);
			}
			$text = rtrim($text).self::TRUNCATION_MARK;
			$truncated = true;
		}

		return array('text' => $text, 'truncated' => $truncated);
	}

	/**
	 * Chaîne complète : choisit la meilleure source, nettoie, plafonne.
	 * Le texte brut est préféré au HTML quand il est réellement présent.
	 *
	 * @param  string $plain    Corps text/plain (éventuellement vide)
	 * @param  string $html     Corps text/html (éventuellement vide)
	 * @param  int    $maxBytes Plafond en octets
	 * @return array            ['text' => string, 'truncated' => bool, 'source' => 'plain'|'html'|'none']
	 */
	public function buildBody($plain, $html, $maxBytes = 0)
	{
		$source = 'none';
		$text = '';
		if (trim((string) $plain) !== '') {
			$source = 'plain';
			$text = (string) $plain;
		} elseif (trim((string) $html) !== '') {
			$source = 'html';
			$text = $this->htmlToText($html);
		}

		$text = $this->stripQuotes($text);
		$text = $this->stripSignature($text);
		$res = $this->finalize($text, $maxBytes);
		$res['source'] = $source;

		return $res;
	}

	/**
	 * Métadonnées des pièces jointes. Le CONTENU n'est jamais lu ni conservé :
	 * on décrit ce qui existe, et le fichier se relit en IMAP à la demande.
	 *
	 * @param  array $parts Liste de ['filename' => , 'mimetype' => , 'filesize' => , 'part_id' => ]
	 * @return array        Liste assainie, sans doublon de (nom, taille)
	 */
	public function attachmentsMeta($parts)
	{
		$res = array();
		$seen = array();
		foreach ((array) $parts as $part) {
			$name = self::decodeMimeHeader(isset($part['filename']) ? $part['filename'] : '');
			$name = trim(str_replace(array("\n", "\r", "\t"), ' ', $name));
			if ($name === '' || dol_strtolower($name) === 'undefined') {
				$name = 'sans-nom';
			}
			$size = (int) (isset($part['filesize']) ? $part['filesize'] : 0);
			$key = dol_strtolower($name).'|'.$size;
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$res[] = array(
				'filename' => dol_trunc($name, 255, 'right', 'UTF-8', 1),
				'mimetype' => isset($part['mimetype']) ? dol_strtolower(trim($part['mimetype'])) : '',
				'filesize' => $size,
				'part_id'  => isset($part['part_id']) ? (string) $part['part_id'] : '',
			);
		}

		return $res;
	}

	/**
	 * Convertit une date d'en-tête en timestamp. Une date illisible vaut 0 :
	 * le collecteur retombera alors sur la date interne du serveur.
	 *
	 * @param  string $value En-tête Date
	 * @return int           Timestamp, ou 0
	 */
	public static function parseDate($value)
	{
		$value = trim((string) $value);
		if ($value === '') {
			return 0;
		}
		$ts = strtotime($value);
		if ($ts === false) {
			// Certains clients ajoutent un commentaire de fuseau : « (CEST) ».
			$ts = strtotime(preg_replace('/\s*\([^)]*\)\s*$/', '', $value));
		}

		return $ts === false ? 0 : (int) $ts;
	}
}
