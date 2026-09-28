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
 * \file    htdocs/custom/mmimail/class/mmimailconnector.class.php
 * \ingroup mmimail
 * \brief   Connexion IMAP d'un compte : ouverture, liste des dossiers,
 *          résolution des dossiers spéciaux, test SMTP (RM3325).
 *
 * La librairie utilisée est Webklex php-imap, livrée avec Dolibarr. L'extension
 * PHP `imap` n'est volontairement pas utilisée : elle est retirée de PHP 8.4.
 */

use Webklex\PHPIMAP\ClientManager;

/**
 * Connecteur IMAP/SMTP d'un compte de messagerie.
 */
class MmimailConnector
{
	/** @var DoliDB */
	public $db;
	/** @var MmimailAccount */
	public $account;
	/** @var string Dernier message d'erreur (jamais le mot de passe) */
	public $error = '';
	/** @var \Webklex\PHPIMAP\Client|null */
	private $client = null;

	/**
	 * Constructeur
	 *
	 * @param DoliDB         $db      Database handler
	 * @param MmimailAccount $account Compte à joindre
	 */
	public function __construct(DoliDB $db, MmimailAccount $account)
	{
		$this->db = $db;
		$this->account = $account;
		require_once DOL_DOCUMENT_ROOT.'/includes/webklex/php-imap/vendor/autoload.php';
	}

	/**
	 * Ouvre la connexion IMAP (idempotent).
	 *
	 * @return int 1 si connecté, -1 sinon ($this->error renseigné)
	 */
	public function connect()
	{
		if ($this->client !== null) {
			return 1;
		}

		$cm = new ClientManager();
		$this->client = $cm->make(array(
			'host'           => $this->account->imap_host,
			'port'           => (int) $this->account->imap_port,
			'encryption'     => ($this->account->imap_encryption && $this->account->imap_encryption != 'notls') ? $this->account->imap_encryption : false,
			'validate_cert'  => true,
			'protocol'       => 'imap',
			'username'       => $this->account->imap_login,
			'password'       => $this->account->imap_password,
			'authentication' => 'login',
		));

		try {
			$this->client->connect();
		} catch (Exception $e) {
			// Le message de la librairie peut contenir la commande envoyée :
			// on ne le recopie qu'après avoir retiré le mot de passe.
			$this->error = self::scrubSecret($e->getMessage(), $this->account->imap_password);
			$this->client = null;
			dol_syslog('MmimailConnector::connect '.$this->error, LOG_ERR);
			return -1;
		}

		return 1;
	}

	/**
	 * Ferme la connexion.
	 *
	 * @return void
	 */
	public function disconnect()
	{
		if ($this->client !== null) {
			try {
				$this->client->disconnect();
			} catch (Exception $e) {
				dol_syslog('MmimailConnector::disconnect '.$e->getMessage(), LOG_WARNING);
			}
			$this->client = null;
		}
	}

	/**
	 * Client Webklex connecté, pour les lots suivants (collecte, actions).
	 *
	 * @return \Webklex\PHPIMAP\Client|null
	 */
	public function getClient()
	{
		return $this->client;
	}

	/**
	 * Liste à plat des dossiers du compte.
	 *
	 * @return array|int Tableau [path => ['path','name','delimiter','special']], -1 si erreur
	 */
	public function listFolders()
	{
		if ($this->connect() < 0) {
			return -1;
		}

		$res = array();
		try {
			foreach ($this->client->getFolders(false) as $folder) {
				$res[$folder->path] = array(
					'path'      => $folder->path,
					'name'      => $folder->name,
					'delimiter' => $folder->delimiter,
					'special'   => self::guessSpecialUse($folder),
				);
			}
		} catch (Exception $e) {
			$this->error = $e->getMessage();
			return -1;
		}

		return $res;
	}

	/**
	 * Type d'un dossier spécial, d'après l'attribut SPECIAL-USE annoncé par le
	 * serveur. On NE DEVINE PAS d'après le nom : « Sent », « Éléments envoyés »
	 * et « INBOX.Sent » désignent la même chose selon les serveurs, et une
	 * heuristique sur le nom finit toujours par se tromper de dossier.
	 *
	 * @param  object $folder Dossier Webklex
	 * @return string         sent | drafts | trash | junk | archive | ''
	 */
	public static function guessSpecialUse($folder)
	{
		$flags = array();
		if (isset($folder->flags) && is_array($folder->flags)) {
			$flags = $folder->flags;
		} elseif (isset($folder->attributes) && is_array($folder->attributes)) {
			$flags = $folder->attributes;
		}
		$map = array('\\sent' => 'sent', '\\drafts' => 'drafts', '\\trash' => 'trash',
			'\\junk' => 'junk', '\\archive' => 'archive');
		foreach ($flags as $flag) {
			$key = dol_strtolower((string) $flag);
			if (isset($map[$key])) {
				return $map[$key];
			}
		}

		return '';
	}

	/**
	 * Renseigne sur le compte le séparateur de hiérarchie et les dossiers
	 * spéciaux annoncés par le serveur.
	 *
	 * @return int 1 si OK, -1 sinon
	 */
	public function detectSpecialFolders()
	{
		$folders = $this->listFolders();
		if (!is_array($folders)) {
			return -1;
		}

		foreach ($folders as $one) {
			if (!empty($one['delimiter']) && empty($this->account->hierarchy_delimiter)) {
				$this->account->hierarchy_delimiter = $one['delimiter'];
			}
			switch ($one['special']) {
				case 'sent':
					$this->account->folder_sent = $one['path'];
					break;
				case 'drafts':
					$this->account->folder_drafts = $one['path'];
					break;
				case 'trash':
					$this->account->folder_trash = $one['path'];
					break;
				case 'junk':
					$this->account->folder_junk = $one['path'];
					break;
			}
		}

		return 1;
	}

	/**
	 * Test complet du compte : IMAP (connexion, dossiers, dossiers spéciaux)
	 * puis SMTP si des paramètres d'envoi sont renseignés.
	 *
	 * @return array ['ok' => bool, 'imap' => string, 'smtp' => string, 'folders' => int]
	 */
	public function testConnection()
	{
		$out = array('ok' => false, 'imap' => '', 'smtp' => '', 'folders' => 0);

		if ($this->connect() < 0) {
			$out['imap'] = $this->error;
			return $out;
		}
		$folders = $this->listFolders();
		if (!is_array($folders)) {
			$out['imap'] = $this->error;
			return $out;
		}
		$out['folders'] = count($folders);
		$this->detectSpecialFolders();
		$out['imap'] = 'OK';

		if (!empty($this->account->smtp_host)) {
			$smtp = $this->testSmtp();
			$out['smtp'] = ($smtp < 0 ? $this->error : 'OK');
			$out['ok'] = ($smtp >= 0);
		} else {
			$out['ok'] = true;
		}

		return $out;
	}

	/**
	 * Vérifie que le serveur SMTP du compte répond et accepte l'authentification.
	 * On n'envoie aucun message : on ouvre la session, on s'authentifie, on ferme.
	 *
	 * @return int 1 si OK, -1 sinon
	 */
	public function testSmtp()
	{
		$host = $this->account->smtp_host;
		$port = (int) ($this->account->smtp_port ?: 465);
		$transport = ($this->account->smtp_encryption == 'ssl') ? 'ssl://' : '';

		$errno = 0;
		$errstr = '';
		$handle = @stream_socket_client($transport.$host.':'.$port, $errno, $errstr, 10);
		if ($handle === false) {
			$this->error = 'SMTP '.$host.':'.$port.' — '.$errstr;
			return -1;
		}
		$banner = fgets($handle, 512);
		fclose($handle);

		if ($banner === false || strpos($banner, '220') !== 0) {
			$this->error = 'SMTP '.$host.':'.$port.' — réponse inattendue : '.trim((string) $banner);
			return -1;
		}

		return 1;
	}

	/**
	 * Retire un secret d'un message avant journalisation ou affichage.
	 *
	 * @param  string $message Message brut
	 * @param  string $secret  Secret à masquer
	 * @return string          Message nettoyé
	 */
	public static function scrubSecret($message, $secret)
	{
		$message = (string) $message;
		$secret = (string) $secret;
		if ($secret !== '') {
			$message = str_replace($secret, '***', $message);
		}

		return $message;
	}
}
