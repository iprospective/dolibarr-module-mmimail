<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailcompose.class.php
 * \ingroup mmimail
 * \brief   Composition d'un message : réponse, transfert, citation, fil (RM3335).
 *
 * Tout ce qui est ici est **pur** : des chaînes entrent, des chaînes sortent,
 * aucun accès à la base ni au réseau. C'est voulu — les fautes de composition
 * (une citation qui mange une ligne, un sujet « Re: Re: Re: », une réponse qui
 * ouvre un nouveau fil chez le destinataire) sont silencieuses et ne se voient
 * que chez lui. Elles se testent donc une par une.
 */

/**
 * Construction des messages sortants.
 */
class MmimailCompose
{
	/**
	 * Préfixes de réponse reconnus, dans les langues qu'on croise.
	 *
	 * Sans cette liste, répondre à « Re: Bonjour » donnerait « Re: Re: Bonjour »,
	 * et la chaîne s'allongerait à chaque aller-retour.
	 */
	const PREFIXES_REPONSE = array('re', 'ref', 'rép', 'rep', 'aw', 'antw', 'sv', 'vs', 'ris');

	/**
	 * Préfixes de transfert reconnus.
	 */
	const PREFIXES_TRANSFERT = array('fw', 'fwd', 'tr', 'wg', 'rv', 'i');

	/**
	 * Le sujet d'une réponse.
	 *
	 * Un seul « Re: » en tête, quel que soit le nombre déjà présent et quelle
	 * que soit la langue du client d'en face.
	 *
	 * @param  string $sujet Sujet d'origine
	 * @return string        Sujet de la réponse
	 */
	public static function sujetReponse($sujet)
	{
		$nu = self::sujetNu($sujet);

		return 'Re: '.$nu;
	}

	/**
	 * Le sujet d'un transfert.
	 *
	 * @param  string $sujet Sujet d'origine
	 * @return string        Sujet du transfert
	 */
	public static function sujetTransfert($sujet)
	{
		return 'Fwd: '.self::sujetNu($sujet);
	}

	/**
	 * Le sujet débarrassé de ses préfixes de réponse et de transfert.
	 *
	 * On retire en boucle : « Re: Fwd: Re: Bonjour » doit rendre « Bonjour ».
	 * Les formes numérotées de certains clients (« Re[2]: ») sont couvertes.
	 *
	 * @param  string $sujet Sujet
	 * @return string        Sujet nu
	 */
	public static function sujetNu($sujet)
	{
		$sujet = trim((string) $sujet);
		$tous = array_merge(self::PREFIXES_REPONSE, self::PREFIXES_TRANSFERT);
		$motif = '/^\s*(?:'.implode('|', array_map(function ($p) {
			return preg_quote($p, '/');
		}, $tous)).')(?:\[\d+\])?\s*:\s*/ui';

		$garde = 0;
		while ($garde < 20 && preg_match($motif, $sujet)) {
			$sujet = preg_replace($motif, '', $sujet);
			$garde++;
		}

		return trim((string) $sujet);
	}

	/**
	 * Les en-têtes qui raccrochent une réponse au bon fil.
	 *
	 * `In-Reply-To` porte le message auquel on répond ; `References` porte la
	 * chaîne complète, à laquelle on ajoute ce message. Sans `References`,
	 * beaucoup de clients ouvrent un fil neuf, et la conversation se coupe en
	 * deux chez le destinataire — c'est la faute la plus courante, et la plus
	 * invisible depuis l'expéditeur.
	 *
	 * La RFC 5322 laisse `References` grandir indéfiniment ; en pratique on
	 * borne, parce qu'un en-tête de plusieurs kilo-octets finit par être tronqué
	 * par un intermédiaire — et un `References` tronqué AU MILIEU d'un
	 * identifiant casse le fil au lieu de l'allonger. On garde donc la racine et
	 * les derniers maillons, ce qui est ce que les clients utilisent.
	 *
	 * @param  string $messageIdOrigine Message-ID du message auquel on répond
	 * @param  string $referencesOrigine En-tête References du message d'origine
	 * @param  int    $maxIds            Nombre d'identifiants conservés
	 * @return array                     ['in_reply_to' => …, 'references' => …]
	 */
	public static function entetesFil($messageIdOrigine, $referencesOrigine = '', $maxIds = 20)
	{
		$origine = self::normaliserMessageId($messageIdOrigine);
		if ($origine === '') {
			// Rien à quoi se raccrocher : on n'invente pas d'en-tête de fil.
			return array('in_reply_to' => '', 'references' => '');
		}

		$chaine = self::extraireMessageIds($referencesOrigine);
		$chaine[] = $origine;

		// Dédoublonner en gardant l'ordre : un client qui répète un identifiant
		// ne doit pas faire grossir la chaîne.
		$vus = array();
		$propre = array();
		foreach ($chaine as $id) {
			if ($id !== '' && !isset($vus[$id])) {
				$vus[$id] = true;
				$propre[] = $id;
			}
		}

		if (count($propre) > $maxIds) {
			// La racine du fil, puis les derniers maillons.
			$propre = array_merge(array($propre[0]), array_slice($propre, -($maxIds - 1)));
		}

		return array('in_reply_to' => $origine, 'references' => implode(' ', $propre));
	}

	/**
	 * Les identifiants d'un en-tête `References` ou `In-Reply-To`.
	 *
	 * @param  string $raw En-tête brut
	 * @return array       Identifiants, chevrons compris
	 */
	public static function extraireMessageIds($raw)
	{
		$out = array();
		if (preg_match_all('/<[^<>\s]+>/', (string) $raw, $m)) {
			$out = $m[0];
		}

		return $out;
	}

	/**
	 * Un Message-ID avec ses chevrons, ou '' s'il n'y a rien d'exploitable.
	 *
	 * Les en-têtes stockés en base le sont parfois sans chevrons ; les en-têtes
	 * de fil en exigent.
	 *
	 * @param  string $id Identifiant
	 * @return string     Identifiant entre chevrons, ou ''
	 */
	public static function normaliserMessageId($id)
	{
		$id = trim((string) $id);
		if ($id === '') {
			return '';
		}
		$ids = self::extraireMessageIds($id);
		if (!empty($ids)) {
			return $ids[0];
		}
		// Pas de chevrons : on en met, à condition que ça ressemble à un id.
		$id = trim($id, '<> ');
		if ($id === '' || strpos($id, ' ') !== false) {
			return '';
		}

		return '<'.$id.'>';
	}

	/**
	 * Le corps d'une réponse : la citation sous l'espace de rédaction.
	 *
	 * La ligne d'attribution tient en une phrase et donne la date et l'auteur :
	 * c'est ce que font les clients, et c'est ce qui permet de s'y retrouver
	 * quand le fil s'allonge.
	 *
	 * @param  string $corpsOrigine Texte du message d'origine
	 * @param  string $auteur       Auteur affiché
	 * @param  int    $date         Date du message d'origine
	 * @param  string $langue       Langue de l'attribution ('fr' ou 'en')
	 * @return string               Corps prêt à éditer
	 */
	public static function corpsReponse($corpsOrigine, $auteur, $date = 0, $langue = 'fr')
	{
		$attribution = self::ligneAttribution($auteur, $date, $langue);
		$cite = self::citer($corpsOrigine);

		// Deux lignes vides en tête : l'utilisateur écrit là, au-dessus de la
		// citation, sans avoir à pousser le texte.
		return "\n\n".$attribution."\n".$cite;
	}

	/**
	 * La ligne qui introduit une citation.
	 *
	 * @param  string $auteur Auteur
	 * @param  int    $date   Date
	 * @param  string $langue 'fr' ou 'en'
	 * @return string         Ligne d'attribution
	 */
	public static function ligneAttribution($auteur, $date = 0, $langue = 'fr')
	{
		$auteur = trim((string) $auteur);
		if ($auteur === '') {
			$auteur = ($langue === 'en' ? 'the sender' : 'l\'expéditeur');
		}
		if ((int) $date > 0) {
			$quand = dol_print_date((int) $date, 'dayhour');

			return ($langue === 'en')
				? 'On '.$quand.', '.$auteur.' wrote:'
				: 'Le '.$quand.', '.$auteur.' a écrit :';
		}

		return ($langue === 'en') ? $auteur.' wrote:' : $auteur.' a écrit :';
	}

	/**
	 * Préfixe chaque ligne d'un « > », à la manière des clients de messagerie.
	 *
	 * Une ligne déjà citée reçoit un chevron de plus — « >> » — ce qui conserve
	 * la profondeur du fil. Une ligne vide reçoit le chevron seul et non « > »
	 * suivi d'une espace : c'est la forme que les clients reconnaissent pour
	 * replier une citation.
	 *
	 * @param  string $texte Texte à citer
	 * @return string        Texte cité
	 */
	public static function citer($texte)
	{
		$texte = str_replace(array("\r\n", "\r"), "\n", (string) $texte);
		if ($texte === '') {
			// Un corps entièrement vide ne donne pas un « > » orphelin : ce
			// serait du bruit dans la réponse. Une ligne vide AU MILIEU d'un
			// texte, elle, garde son chevron — c'est ce que les clients
			// replient.
			return '';
		}
		$lignes = explode("\n", $texte);
		$out = array();
		foreach ($lignes as $l) {
			if ($l === '') {
				$out[] = '>';
			} elseif (substr($l, 0, 1) === '>') {
				$out[] = '>'.$l;
			} else {
				$out[] = '> '.$l;
			}
		}

		return implode("\n", $out);
	}

	/**
	 * Le corps d'un transfert : l'original annoncé puis recopié tel quel.
	 *
	 * Un transfert ne CITE pas, il reproduit : le destinataire doit recevoir le
	 * message comme il a été écrit, pas une version chevronnée.
	 *
	 * @param  string $corpsOrigine Texte d'origine
	 * @param  array  $entetes      ['from' =>, 'to' =>, 'date' =>, 'subject' =>]
	 * @param  string $langue       'fr' ou 'en'
	 * @return string               Corps prêt à éditer
	 */
	public static function corpsTransfert($corpsOrigine, $entetes = array(), $langue = 'fr')
	{
		$titre = ($langue === 'en') ? '-------- Forwarded Message --------'
			: '-------- Message transféré --------';
		$libelles = ($langue === 'en')
			? array('subject' => 'Subject', 'date' => 'Date', 'from' => 'From', 'to' => 'To')
			: array('subject' => 'Sujet', 'date' => 'Date', 'from' => 'De', 'to' => 'Pour');

		$lignes = array('', '', $titre);
		foreach (array('subject', 'date', 'from', 'to') as $cle) {
			if (!empty($entetes[$cle])) {
				$v = $entetes[$cle];
				if ($cle === 'date' && is_numeric($v)) {
					$v = dol_print_date((int) $v, 'dayhour');
				}
				$lignes[] = $libelles[$cle].' : '.$v;
			}
		}
		$lignes[] = '';
		$lignes[] = (string) $corpsOrigine;

		return implode("\n", $lignes);
	}

	/**
	 * Les destinataires d'une réponse.
	 *
	 * « Répondre » va à `Reply-To` s'il existe, sinon à `From`. « Répondre à
	 * tous » ajoute les autres destinataires — en retirant NOS propres adresses,
	 * sinon on s'écrit à soi-même à chaque échange.
	 *
	 * @param  array $entetes    ['from' =>, 'reply_to' =>, 'to' => [], 'cc' => []]
	 * @param  array $miennes    Nos adresses, à ne pas remettre en destinataire
	 * @param  bool  $aTous      Répondre à tous
	 * @return array             ['to' => [...], 'cc' => [...]]
	 */
	public static function destinatairesReponse($entetes, $miennes = array(), $aTous = false)
	{
		$norm = function ($a) {
			return strtolower(trim((string) $a));
		};
		$miennes = array_map($norm, (array) $miennes);

		$replyTo = isset($entetes['reply_to']) ? trim((string) $entetes['reply_to']) : '';
		$from = isset($entetes['from']) ? trim((string) $entetes['from']) : '';
		$principal = ($replyTo !== '' ? $replyTo : $from);

		$to = array();
		if ($principal !== '') {
			$to[] = $principal;
		}
		$cc = array();

		if ($aTous) {
			foreach (array('to', 'cc') as $champ) {
				foreach ((array) (isset($entetes[$champ]) ? $entetes[$champ] : array()) as $a) {
					$a = trim((string) $a);
					if ($a === '') {
						continue;
					}
					// Ni nous-mêmes, ni celui qui est déjà en destinataire.
					if (in_array($norm($a), $miennes, true)) {
						continue;
					}
					$deja = false;
					foreach (array_merge($to, $cc) as $vu) {
						if ($norm($vu) === $norm($a)) {
							$deja = true;
							break;
						}
					}
					if (!$deja) {
						$cc[] = $a;
					}
				}
			}
		}

		return array('to' => $to, 'cc' => $cc);
	}
}
