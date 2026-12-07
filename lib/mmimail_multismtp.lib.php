<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/lib/mmimail_multismtp.lib.php
 * \ingroup mmimail
 * \brief   Lecture de la configuration multismtp, pour la reprendre (RM3346).
 *
 * Séparé du script `scripts/mmimail_import_multismtp.php` parce qu'un script
 * exécutable n'est pas importable : un test qui l'inclut le LANCE. Les
 * fonctions pures vivent donc ici, où elles se testent sans base.
 */

/**
 * Les configurations multismtp, par utilisateur.
 *
 * Colonnes nommées une par une : `llx_user2smtp` contient des mots de passe en
 * clair, et un `SELECT *` les ferait entrer dans tout ce qui journalise la
 * requête.
 *
 * @param  DoliDB $db Base
 * @return array      Lignes, avec l'utilisateur joint
 */
function mmimailMultismtpRows($db)
{
	$P = MAIN_DB_PREFIX;
	$sql = "SELECT s.fk_user, s.smtp_server, s.smtp_port, s.smtp_tls, s.smtp_starttls,";
	$sql .= " s.smtp_id, s.smtp_pw, s.imap_server, s.imap_port, s.imap_tls, s.imap_id,";
	$sql .= " s.imap_pw, s.imap_folder,";
	$sql .= " u.login, u.email, u.firstname, u.lastname, u.statut";
	$sql .= " FROM ".$P."user2smtp s";
	$sql .= " INNER JOIN ".$P."user u ON u.rowid = s.fk_user";
	$sql .= " ORDER BY u.login";
	$out = array();
	$resql = $db->query($sql);
	while ($resql && ($o = $db->fetch_object($resql))) {
		$out[] = $o;
	}

	return $out;
}

/**
 * Ce qui manque pour qu'une ligne multismtp devienne un compte utilisable.
 *
 * Fonction pure : testable sans base. Un compte sans adresse ou sans serveur
 * IMAP ne sert à rien — mieux vaut le dire que créer une fiche inerte.
 *
 * @param  object $row Ligne multismtp (avec u.email, u.statut)
 * @return array       Libellés des manques, vide si la ligne est complète
 */
function mmimailMultismtpGaps($row)
{
	$gaps = array();
	if (empty($row->email)) {
		$gaps[] = "l'utilisateur n'a pas d'adresse email dans Dolibarr";
	}
	// Le serveur IMAP peut venir de la ligne OU des constantes globales de
	// multismtp : c'est le cas le plus fréquent, et le seul observé ici.
	if (empty($row->imap_server) && !getDolGlobalString('MULTISMTP_IMAP_CONF_SERVER')) {
		$gaps[] = 'pas de serveur IMAP, ni par utilisateur ni en configuration globale';
	}
	if (empty($row->imap_pw)) {
		$gaps[] = 'pas de mot de passe IMAP (le dépôt dans Envoyés sera impossible)';
	}
	if (isset($row->statut) && (int) $row->statut === 0) {
		$gaps[] = 'utilisateur désactivé dans Dolibarr';
	}

	return $gaps;
}

/**
 * Le chiffrement du transport, à partir des drapeaux de multismtp.
 *
 * multismtp porte deux drapeaux séparés (`tls` et `starttls`) là où mmimail
 * attend un seul mot. `tls` chez multismtp signifie « connexion chiffrée dès
 * l'ouverture », donc `ssl` ; `starttls` signifie « négociée après coup ».
 *
 * @param  int $tls      Drapeau tls
 * @param  int $starttls Drapeau starttls
 * @return string        'ssl', 'tls' ou ''
 */
function mmimailEncryptionFromFlags($tls, $starttls)
{
	if (!empty($starttls)) {
		return 'tls';
	}
	if (!empty($tls)) {
		return 'ssl';
	}

	return '';
}
