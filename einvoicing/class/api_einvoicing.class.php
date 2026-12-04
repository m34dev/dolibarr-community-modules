<?php
/*
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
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
 * \file    htdocs/einvoicing/class/api_einvoicing.class.php
 * \ingroup einvoicing
 * \brief   REST API of the e-invoicing module (read only for now).
 *
 * Served at /api/index.php/einvoicingapi/...
 *
 * The endpoint is "einvoicingapi" and not "einvoicing" on purpose: the REST entry point of the core
 * derives the class to register from the first segment of the URL, and the business class EInvoicing
 * already answers to "Einvoicing" (class names are case insensitive in PHP). The "api" suffix is the
 * convention of the module builder template; the core strips it to find this file, on every core the
 * module supports (18 and above).
 */

use Luracast\Restler\RestException;

require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';	// @phpstan-ignore requireOnce.fileNotFound (PHPStan takes DOL_DOCUMENT_ROOT from install/inc.php of the core, where it is '..')
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';	// @phpstan-ignore requireOnce.fileNotFound (PHPStan takes DOL_DOCUMENT_ROOT from install/inc.php of the core, where it is '..')
require_once __DIR__.'/einvoicing.class.php';
require_once __DIR__.'/einvoicingsyncpending.class.php';
require_once __DIR__.'/providers/PDPProviderManager.class.php';
require_once __DIR__.'/../lib/einvoicing.lib.php';


/**
 * API of the e-invoicing module
 *
 * @access protected
 * @class  DolibarrApiAccess {@requires user,external}
 */
class EInvoicingApi extends DolibarrApi
{
	/**
	 * @var EInvoicing	Business class of the module
	 */
	private $einvoicing;

	/**
	 * Constructor
	 */
	public function __construct()
	{
		global $db, $langs;

		$this->db = $db;
		$this->einvoicing = new EInvoicing($this->db);

		$langs->load('einvoicing@einvoicing');
	}


	/**
	 * Get the status of the e-invoicing system
	 *
	 * Tells whether the module is configured, which Access Point it talks to and whether a token is stored for it,
	 * whether the company setup is complete enough to issue e-invoices, and how the synchronization is doing.
	 * Nothing here calls the Access Point unless checkremote is set.
	 *
	 * @param	int		$checkremote	1 to also call the health check of the Access Point (needs the e-invoicing write permission, since it may refresh the token and writes the call log)
	 * @return	array<string,mixed>		Status of the e-invoicing system
	 *
	 * @url	GET status
	 *
	 * @throws	RestException	403		Not allowed
	 */
	public function getSystemStatus($checkremote = 0)
	{
		global $mysoc;

		if (!DolibarrApiAccess::$user->hasRight('einvoicing', 'read')) {
			throw self::refusal(403);
		}
		if ($checkremote && !DolibarrApiAccess::$user->hasRight('einvoicing', 'write')) {
			throw self::refusal(403, 'Parameter checkremote needs the e-invoicing write permission');
		}

		$providerCode = getDolGlobalString('EINVOICING_PDP');
		$provider = null;
		if ($providerCode !== '' && $providerCode !== '-1') {
			$manager = new PDPProviderManager($this->db);
			$provider = $manager->getProvider($providerCode);
		} else {
			$providerCode = '';
		}

		// Never the token itself: only whether there is one and until when it is valid.
		$token = array('stored' => false, 'expired' => true, 'expires_at' => null);
		if ($provider instanceof AbstractPDPProvider) {
			$tokenData = $provider->getTokenData();
			$token['stored'] = !empty($tokenData['token']);
			$token['expired'] = $provider->isTokenExpired();
			$token['expires_at'] = empty($tokenData['token_expires_at']) ? null : (int) $tokenData['token_expires_at'];
		}

		$companyCheck = $this->einvoicing->validateMyCompanyConfiguration();

		$syncHealth = einvoicingSyncJobHealth($this->db);

		$result = array(
			'module' => array(
				'version' => $this->getModuleVersion(),
				'enabled' => isModEnabled('einvoicing'),
			),
			'configured' => ($this->einvoicing->checkModulePrerequisites() > 0),
			'mode' => getDolGlobalInt('EINVOICING_LIVE') ? 'production' : 'test',
			'access_point' => array(
				'code' => $providerCode,
				'name' => ($provider instanceof AbstractPDPProvider) ? (string) $provider->name : '',
				'available' => ($provider instanceof AbstractPDPProvider),
				'generation_only' => (bool) getDolGlobalInt('EINVOICING_ONLY_GENERATE'),
				'token' => $token,
			),
			'protocol' => array(
				'code' => getDolGlobalString('EINVOICING_PROTOCOL'),
				'profile' => getDolGlobalString('EINVOICING_XML_PROFILE'),
			),
			'company' => array(
				'electronic_address' => $this->einvoicing->getSellerCommunicationURI(0),
				'country_code' => (string) $mysoc->country_code,
				'configuration' => array(
					// 1 = complete, 0 = warnings only, -1 = errors that prevent issuing e-invoices
					'result' => (int) $companyCheck['res'],
					'messages' => $this->htmlMessageToList($companyCheck['message']),
				),
			),
			'synchronization' => array(
				'last_flow_update' => $this->getLastFlowUpdate($providerCode),
				'pending_flows' => $this->countPendingFlows(),
				'scheduled_job' => array(
					'state' => einvoicingSyncJobState($syncHealth),
					'enabled' => $syncHealth !== null && $syncHealth['enabled'],
					'last_run' => ($syncHealth !== null && $syncHealth['datelastrun'] > 0) ? $syncHealth['datelastrun'] : null,
					'next_run' => ($syncHealth !== null && $syncHealth['datenextrun'] > 0) ? $syncHealth['datenextrun'] : null,
				),
			),
			'remote_check' => null,
		);

		if ($checkremote) {
			if ($provider instanceof AbstractPDPProvider) {
				$health = $provider->checkHealth();
				// The providers do not agree on the code: true for some, the HTTP code 200 for others.
				$statusCode = $health['status_code'] ?? false;
				$result['remote_check'] = array(
					'reachable' => ($statusCode === true || (int) $statusCode === 200),
					'message' => dol_string_nohtmltag((string) ($health['message'] ?? '')),
				);
			} else {
				$result['remote_check'] = array(
					'reachable' => false,
					'message' => 'No Access Point is configured',
				);
			}
		}

		return $result;
	}


	/**
	 * List the e-invoice statuses
	 *
	 * The codes this API returns, with their label: the internal statuses of Dolibarr (below 100) and the lifecycle
	 * statuses of the French reform (200 to 213).
	 *
	 * @return	array<int,array{code:int,label:string,type:string}>	List of statuses
	 *
	 * @url	GET statuses
	 *
	 * @throws	RestException	403		Not allowed
	 */
	public function getStatuses()
	{
		if (!DolibarrApiAccess::$user->hasRight('einvoicing', 'read')) {
			throw self::refusal(403);
		}

		$codes = array_keys(EInvoicing::STATUS_LABEL_KEYS);
		sort($codes);

		$statuses = array();
		foreach ($codes as $code) {
			$statuses[] = array(
				'code' => (int) $code,
				'label' => $this->einvoicing->getStatusLabel($code),
				'type' => ($code >= EInvoicing::STATUS_DEPOSITED ? 'lifecycle' : 'internal'),
			);
		}

		return $statuses;
	}


	/**
	 * Get the e-invoice status of a customer invoice
	 *
	 * @param	int		$id		ID of the customer invoice
	 * @return	array<string,mixed>	E-invoice status of the invoice
	 *
	 * @url	GET invoices/{id}
	 *
	 * @throws	RestException	403		Not allowed
	 * @throws	RestException	404		Invoice not found
	 */
	public function getInvoiceStatus($id)
	{
		$invoice = $this->fetchCustomerInvoice($id);

		$status = $this->einvoicing->fetchLastknownInvoiceStatus($invoice->id, (string) $invoice->ref);

		$reasonCode = (string) ($status['reasonCode'] ?? '');
		$lastMessage = $this->fetchLastLifecycleMessage($invoice->id, $invoice->element);

		return array(
			'id' => (int) $invoice->id,
			'ref' => (string) $invoice->ref,
			'element' => $invoice->element,
			'managed' => $this->einvoicing->mustManageEInvoice($invoice),
			'status' => array(
				'code' => (int) $status['code'],
				'label' => (string) $status['status'],
				'stored_code' => (int) $status['storedcode'],
			),
			'info' => (string) $status['info'],
			'reason' => array(
				'code' => $reasonCode,
				'label' => $lastMessage ? $this->einvoicing->getReasonLabel($lastMessage['status_code'], $reasonCode) : $reasonCode,
			),
			'flow_id' => (string) $status['flow_id'],
			'other_provider' => (string) $status['otherprovider'],
			'file_generated' => !empty($status['file']),
			'transmitted' => !empty($status['transmitted']),
			'ever_transmitted' => !empty($status['everTransmitted']),
			'send_locked' => $this->einvoicing->isSendLocked($invoice->id, (string) $invoice->ref),
			'override_routing_id' => (string) $status['override_routing_id'],
			'ap_precheck' => array(
				'status' => (string) $status['ap_precheck_status'],
				'result' => (string) $status['ap_precheck_result'],
			),
			'processing_rule' => $this->einvoicing->getFlowProcessingRule($invoice->id, $invoice->element),
			'last_lifecycle_message' => $lastMessage,
		);
	}


	/**
	 * Get the lifecycle history of a customer invoice
	 *
	 * Every lifecycle status received from or sent to the Access Point for this invoice, oldest first.
	 *
	 * @param	int		$id		ID of the customer invoice
	 * @return	array<int,array<string,mixed>>	Lifecycle messages
	 *
	 * @url	GET invoices/{id}/lifecycle
	 *
	 * @throws	RestException	403		Not allowed
	 * @throws	RestException	404		Invoice not found
	 * @throws	RestException	503		Error when reading the history
	 */
	public function getInvoiceLifecycle($id)
	{
		$invoice = $this->fetchCustomerInvoice($id);

		return $this->fetchLifecycleMessages($invoice->id, $invoice->element);
	}


	/**
	 * Get the e-invoice status of a supplier invoice
	 *
	 * The current status is the last lifecycle status the Access Point accepted. When the last status we sent is
	 * still pending or was refused by the Access Point, it is returned as last_sent_status.
	 *
	 * @param	int		$id		ID of the supplier invoice
	 * @return	array<string,mixed>	E-invoice status of the invoice
	 *
	 * @url	GET supplierinvoices/{id}
	 *
	 * @throws	RestException	403		Not allowed
	 * @throws	RestException	404		Invoice not found
	 */
	public function getSupplierInvoiceStatus($id)
	{
		$invoice = $this->fetchSupplierInvoice($id);

		$link = $this->fetchExtLink($invoice->id, $invoice->element);

		$current = $this->fetchLastLifecycleMessage($invoice->id, $invoice->element, true);
		$last = $this->fetchLastLifecycleMessage($invoice->id, $invoice->element);

		$lastSent = null;
		if ($last && in_array($last['validation_status'], array('Pending', 'Error'), true)) {
			$lastSent = $last;
		}

		return array(
			'id' => (int) $invoice->id,
			'ref' => (string) $invoice->ref,
			'ref_supplier' => (string) $invoice->ref_supplier,
			'element' => $invoice->element,
			// A supplier invoice keyed in by hand has no link until a received flow is attached to it.
			'received' => ($link !== null),
			'provider' => $link ? $link['provider'] : '',
			'flow_id' => $link ? $link['flow_id'] : '',
			'status' => array(
				'code' => $current ? $current['status_code'] : EInvoicing::STATUS_UNKNOWN,
				'label' => $current ? $current['status_label'] : $this->einvoicing->getStatusLabel(EInvoicing::STATUS_UNKNOWN),
			),
			'reason' => array(
				'code' => $current ? $current['reason_code'] : '',
				'label' => $current ? $current['reason_label'] : '',
			),
			'status_message' => $current ? $current['status_message'] : '',
			'last_sent_status' => $lastSent,
			'processing_rule' => $this->einvoicing->getFlowProcessingRule($invoice->id, $invoice->element),
		);
	}


	/**
	 * Get the lifecycle history of a supplier invoice
	 *
	 * Every lifecycle status received from or sent to the Access Point for this invoice, oldest first.
	 *
	 * @param	int		$id		ID of the supplier invoice
	 * @return	array<int,array<string,mixed>>	Lifecycle messages
	 *
	 * @url	GET supplierinvoices/{id}/lifecycle
	 *
	 * @throws	RestException	403		Not allowed
	 * @throws	RestException	404		Invoice not found
	 * @throws	RestException	503		Error when reading the history
	 */
	public function getSupplierInvoiceLifecycle($id)
	{
		$invoice = $this->fetchSupplierInvoice($id);

		return $this->fetchLifecycleMessages($invoice->id, $invoice->element);
	}


	/**
	 * Exception that makes Restler answer with an HTTP error.
	 *
	 * @param	int		$httpCode	HTTP status code
	 * @param	?string	$message	Error message
	 * @return	RestException
	 */
	private static function refusal($httpCode, $message = null)
	{
		// @phpstan-ignore argument.type (the PHPDoc of RestException types the code as a string on the older cores, 18.0 among them, an int on the newer ones; Restler itself takes both)
		return new RestException($httpCode, $message);
	}

	/**
	 * Load a customer invoice the API user may read.
	 *
	 * @param	int		$id		ID of the customer invoice
	 * @return	Facture
	 *
	 * @throws	RestException	403		Not allowed
	 * @throws	RestException	404		Invoice not found
	 */
	private function fetchCustomerInvoice($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('einvoicing', 'read') || !DolibarrApiAccess::$user->hasRight('facture', 'lire')) {
			throw self::refusal(403);
		}

		$invoice = new Facture($this->db);
		if ($invoice->fetch((int) $id) <= 0) {
			throw self::refusal(404, 'Invoice not found');
		}

		if (!DolibarrApi::_checkAccessToResource('facture', $invoice->id)) {
			throw self::refusal(403, 'Access not allowed for login '.DolibarrApiAccess::$user->login);
		}

		return $invoice;
	}

	/**
	 * Load a supplier invoice the API user may read.
	 *
	 * @param	int		$id		ID of the supplier invoice
	 * @return	FactureFournisseur
	 *
	 * @throws	RestException	403		Not allowed
	 * @throws	RestException	404		Invoice not found
	 */
	private function fetchSupplierInvoice($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('einvoicing', 'read') || !DolibarrApiAccess::$user->hasRight('fournisseur', 'facture', 'lire')) {
			throw self::refusal(403);
		}

		$invoice = new FactureFournisseur($this->db);
		if ($invoice->fetch((int) $id) <= 0) {
			throw self::refusal(404, 'Supplier invoice not found');
		}

		if (!DolibarrApi::_checkAccessToResource('fournisseur', $invoice->id, 'facture_fourn', 'facture')) {
			throw self::refusal(403, 'Access not allowed for login '.DolibarrApiAccess::$user->login);
		}

		return $invoice;
	}

	/**
	 * Lifecycle messages of an invoice, oldest first.
	 *
	 * @param	int		$elementId		ID of the invoice
	 * @param	string	$elementType	Element of the invoice ('facture', 'invoice_supplier')
	 * @return	array<int,array<string,mixed>>
	 *
	 * @throws	RestException	503		Error when reading the history
	 */
	private function fetchLifecycleMessages($elementId, $elementType)
	{
		$sql = "SELECT rowid, flow_id, provider, direction, lc_status, lc_status_message, lc_validation_status, lc_validation_message,";
		$sql .= " lc_reason_code, lc_recipient_roles, date_creation";
		$sql .= " FROM ".$this->db->prefix()."einvoicing_lifecycle_msg";
		$sql .= " WHERE element_type = '".$this->db->escape($elementType)."'";
		$sql .= " AND element_id = ".((int) $elementId);
		$sql .= " ORDER BY rowid ASC";

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw self::refusal(503, 'Error when reading the lifecycle history: '.$this->db->lasterror());
		}

		$messages = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$messages[] = $this->formatLifecycleMessage($obj, $elementType);
		}
		$this->db->free($resql);

		return $messages;
	}

	/**
	 * Last lifecycle message of an invoice.
	 *
	 * @param	int		$elementId		ID of the invoice
	 * @param	string	$elementType	Element of the invoice ('facture', 'invoice_supplier')
	 * @param	bool	$onlyAccepted	Only a message the Access Point accepted (validation status Ok)
	 * @return	?array<string,mixed>	The message, null when there is none
	 */
	private function fetchLastLifecycleMessage($elementId, $elementType, $onlyAccepted = false)
	{
		$sql = "SELECT rowid, flow_id, provider, direction, lc_status, lc_status_message, lc_validation_status, lc_validation_message,";
		$sql .= " lc_reason_code, lc_recipient_roles, date_creation";
		$sql .= " FROM ".$this->db->prefix()."einvoicing_lifecycle_msg";
		$sql .= " WHERE element_type = '".$this->db->escape($elementType)."'";
		$sql .= " AND element_id = ".((int) $elementId);
		if ($onlyAccepted) {
			$sql .= " AND lc_validation_status = 'Ok'";
		}
		$sql .= " ORDER BY rowid DESC";
		$sql .= $this->db->plimit(1);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return null;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return $obj ? $this->formatLifecycleMessage($obj, $elementType) : null;
	}

	/**
	 * Shape a row of llx_einvoicing_lifecycle_msg for the API.
	 *
	 * @param	object	$obj			Row
	 * @param	string	$elementType	Element of the invoice
	 * @return	array<string,mixed>
	 */
	private function formatLifecycleMessage($obj, $elementType)
	{
		$statusCode = (int) $obj->lc_status;
		$reasonCode = (string) $obj->lc_reason_code;

		return array(
			'id' => (int) $obj->rowid,
			'date' => (int) $this->db->jdate($obj->date_creation),
			'direction' => (string) $obj->direction,
			'provider' => (string) $obj->provider,
			'flow_id' => (string) $obj->flow_id,
			'status_code' => $statusCode,
			'status_label' => $this->einvoicing->getStatusLabel($statusCode, $elementType, (string) $obj->lc_recipient_roles),
			'status_message' => (string) $obj->lc_status_message,
			'reason_code' => $reasonCode,
			'reason_label' => $this->einvoicing->getReasonLabel($statusCode, $reasonCode),
			'recipient_roles' => (string) $obj->lc_recipient_roles,
			// Only meaningful for a status we sent (direction OUT): Ok, Pending or Error at the Access Point
			'validation_status' => (string) $obj->lc_validation_status,
			'validation_message' => (string) $obj->lc_validation_message,
		);
	}

	/**
	 * Link of an element with the Access Point, if any.
	 *
	 * @param	int		$elementId		ID of the element
	 * @param	string	$elementType	Element type
	 * @return	?array{provider:string,flow_id:string}
	 */
	private function fetchExtLink($elementId, $elementType)
	{
		$sql = "SELECT provider, flow_id FROM ".$this->db->prefix()."einvoicing_extlinks";
		$sql .= " WHERE element_type = '".$this->db->escape($elementType)."'";
		$sql .= " AND element_id = ".((int) $elementId);
		$sql .= " ORDER BY rowid DESC";
		$sql .= $this->db->plimit(1);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return null;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return $obj ? array('provider' => (string) $obj->provider, 'flow_id' => (string) $obj->flow_id) : null;
	}

	/**
	 * Date of the most recent flow update received from the Access Point, for the current entity.
	 *
	 * Same source as AbstractPDPProvider::getLastSyncDate(), which the synchronization starts from.
	 *
	 * @param	string	$providerCode	Code of the Access Point (EINVOICING_PDP)
	 * @return	?int					Timestamp, null when nothing was synchronized yet
	 */
	private function getLastFlowUpdate($providerCode)
	{
		global $conf;

		if ($providerCode === '') {
			return null;
		}

		$sql = "SELECT MAX(updatedat) as last_update FROM ".$this->db->prefix()."einvoicing_document";
		$sql .= " WHERE provider = '".$this->db->escape((string) preg_replace('/ViaPartner$/', '', $providerCode))."'";
		$sql .= " AND entity = ".((int) $conf->entity);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return null;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return ($obj && !empty($obj->last_update)) ? (int) $this->db->jdate($obj->last_update) : null;
	}

	/**
	 * Number of received flows the synchronization could not process and that wait for a manual action.
	 *
	 * @return	int
	 */
	private function countPendingFlows()
	{
		global $conf;

		$sql = "SELECT COUNT(rowid) as nb FROM ".$this->db->prefix()."einvoicing_sync_pending";
		$sql .= " WHERE status = ".((int) EInvoicingSyncPending::STATUS_PENDING);
		$sql .= " AND entity = ".((int) $conf->entity);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return 0;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return $obj ? (int) $obj->nb : 0;
	}

	/**
	 * Version of the module, as its descriptor declares it.
	 *
	 * @return	string
	 */
	private function getModuleVersion()
	{
		require_once __DIR__.'/../core/modules/modEInvoicing.class.php';
		$module = new modEInvoicing($this->db);

		return (string) $module->version;
	}

	/**
	 * Turn a message built for the setup pages (lines separated by <br>) into a list of plain text lines.
	 *
	 * @param	string	$html	Message
	 * @return	array<int,string>
	 */
	private function htmlMessageToList($html)
	{
		$lines = array();
		foreach (preg_split('/<br\s*\/?>/i', (string) $html) ?: array() as $line) {
			$line = trim(dol_string_nohtmltag($line));
			if ($line !== '') {
				$lines[] = $line;
			}
		}

		return $lines;
	}
}
