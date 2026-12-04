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
 * or see https://www.gnu.org/
 */

/**
 *      \file       test/phpunit/EInvoicingApiTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for the REST API of the module (class/api_einvoicing.class.php).
 *      \remarks    To run this script as CLI: phpunit filename.php
 *
 * The methods of the API class are called directly, the way Restler calls them once it has
 * authenticated the request: DolibarrApiAccess::$user is the user the API key belongs to.
 */

use Luracast\Restler\RestException;

global $conf, $user, $langs, $db;

// See RecipientDirectoryTest.php for why DOLIBARR_HTDOCS is honoured before the relative path.
$dolibarrHtdocs = getenv('DOLIBARR_HTDOCS');
if (!$dolibarrHtdocs) {
	$dolibarrHtdocs = dirname(__FILE__) . '/../../htdocs';
}
if (!file_exists($dolibarrHtdocs . '/master.inc.php')) {
	throw new \RuntimeException('Could not locate master.inc.php under "' . $dolibarrHtdocs . '/". Set the environment variable (export DOLIBARR_HTDOCS=...) to the htdocs directory of the Dolibarr instance to test against.');
}

require_once $dolibarrHtdocs . '/master.inc.php';
require_once DOL_DOCUMENT_ROOT . '/api/class/api.class.php';
require_once DOL_DOCUMENT_ROOT . '/api/class/api_access.class.php';
dol_include_once('einvoicing/class/api_einvoicing.class.php');
require_once __DIR__ . '/CommonClassTestCompat.inc.php';

if (empty($user->id)) {
	print "Load permissions for admin user nb 1\n";
	$user->fetch(1);
	// User::loadRights() only exists from Dolibarr 19 on, older versions name it getrights()
	if (method_exists($user, 'loadRights')) {
		$user->loadRights();
	} else {
		$user->getrights();
	}
}
$conf->global->MAIN_DISABLE_ALL_MAILS = 1;


/**
 * Tests on the read routes of the e-invoicing REST API.
 *
 * The lifecycle rows are written on invoices of the demo database, inside the transaction
 * CommonClassTest rolls back.
 */
class EInvoicingApiTest extends CommonClassTest
{
	/**
	 * Every test starts as an API user with all the read rights the routes need.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		DolibarrApiAccess::$user = $this->makeApiUser(true, false, true);
	}

	/**
	 * An API user, built from the user of the test with the rights forced in memory so the test
	 * does not depend on the rights the demo database grants to that user.
	 *
	 * @param	bool	$einvoicingRead		Grant the e-invoicing read permission
	 * @param	bool	$einvoicingWrite	Grant the e-invoicing write permission
	 * @param	bool	$invoiceRead		Grant the customer and supplier invoice read permissions
	 * @return	User
	 */
	private function makeApiUser($einvoicingRead, $einvoicingWrite, $invoiceRead)
	{
		global $db, $user;

		$apiUser = new User($db);
		$apiUser->fetch($user->id);
		if (method_exists($apiUser, 'loadRights')) {
			$apiUser->loadRights();
		} else {
			$apiUser->getrights();
		}
		$apiUser->socid = 0;

		$rights = $apiUser->rights;
		$rights->einvoicing = (object) array('read' => (int) $einvoicingRead, 'write' => (int) $einvoicingWrite);

		if (!isset($rights->facture) || !is_object($rights->facture)) {
			$rights->facture = new stdClass();
		}
		$rights->facture->lire = (int) $invoiceRead;

		if (!isset($rights->fournisseur) || !is_object($rights->fournisseur)) {
			$rights->fournisseur = new stdClass();
		}
		if (!isset($rights->fournisseur->facture) || !is_object($rights->fournisseur->facture)) {
			$rights->fournisseur->facture = new stdClass();
		}
		$rights->fournisseur->facture->lire = (int) $invoiceRead;
		// The core reads the supplier invoice rights here when the new supplier modules are on
		if (!isset($rights->supplier_invoice) || !is_object($rights->supplier_invoice)) {
			$rights->supplier_invoice = new stdClass();
		}
		$rights->supplier_invoice->lire = (int) $invoiceRead;

		// See every thirdparty, so the access to the invoice does not depend on sales representatives
		if (!isset($rights->societe) || !is_object($rights->societe)) {
			$rights->societe = new stdClass();
		}
		if (!isset($rights->societe->client) || !is_object($rights->societe->client)) {
			$rights->societe->client = new stdClass();
		}
		$rights->societe->client->voir = 1;

		return $apiUser;
	}

	/**
	 * Id of an invoice of the demo database, or skip the test when there is none.
	 *
	 * @param	string	$table		'facture' or 'facture_fourn'
	 * @return	int
	 */
	private function firstInvoiceId($table)
	{
		global $db, $conf;

		$resql = $db->query("SELECT rowid FROM " . $db->prefix() . $table . " WHERE entity = " . ((int) $conf->entity) . " ORDER BY rowid ASC" . $db->plimit(1));
		$obj = $resql ? $db->fetch_object($resql) : null;
		if (!$obj) {
			$this->markTestSkipped('No ' . $table . ' in the database to attach lifecycle rows to');
		}

		return (int) $obj->rowid;
	}

	/**
	 * Write the rows the synchronization leaves for an invoice, with a clean history first.
	 *
	 * @param	int								$elementId		Invoice id
	 * @param	string							$elementType	'facture' or 'invoice_supplier'
	 * @param	int								$syncStatus		Status kept in llx_einvoicing_extlinks
	 * @param	array<int,array<string,mixed>>	$messages		Lifecycle rows, oldest first
	 * @return	void
	 */
	private function writeHistory($elementId, $elementType, $syncStatus, $messages)
	{
		global $db, $user;

		$db->query("DELETE FROM " . $db->prefix() . "einvoicing_extlinks WHERE element_type = '" . $db->escape($elementType) . "' AND element_id = " . ((int) $elementId));
		$db->query("DELETE FROM " . $db->prefix() . "einvoicing_lifecycle_msg WHERE element_type = '" . $db->escape($elementType) . "' AND element_id = " . ((int) $elementId));

		$provider = getDolGlobalString('EINVOICING_PDP', 'TEST');

		$sql = "INSERT INTO " . $db->prefix() . "einvoicing_extlinks (element_id, element_type, provider, date_creation, fk_user_creat, flow_id, syncstatus, syncref, synccomment)";
		$sql .= " VALUES (" . ((int) $elementId) . ", '" . $db->escape($elementType) . "', '" . $db->escape($provider) . "', '" . $db->idate(dol_now()) . "', " . ((int) $user->id);
		$sql .= ", 'flow-api-test', " . ((int) $syncStatus) . ", 'API-TEST', 'Comment of the last sync')";
		$this->assertNotFalse($db->query($sql), (string) $db->lasterror());

		foreach ($messages as $i => $message) {
			$sql = "INSERT INTO " . $db->prefix() . "einvoicing_lifecycle_msg";
			$sql .= " (element_id, element_type, provider, flow_id, direction, lc_status, lc_status_message, lc_validation_status, lc_validation_message, lc_reason_code, lc_recipient_roles, date_creation, fk_user_creat)";
			$sql .= " VALUES (" . ((int) $elementId) . ", '" . $db->escape($elementType) . "', '" . $db->escape($provider) . "', 'flow-api-test'";
			$sql .= ", '" . $db->escape($message['direction']) . "', " . ((int) $message['status']) . ", '" . $db->escape($message['message'] ?? '') . "'";
			$sql .= ", '" . $db->escape($message['validation'] ?? 'Ok') . "', '', '" . $db->escape($message['reason'] ?? '') . "', '" . $db->escape($message['roles'] ?? '') . "'";
			$sql .= ", '" . $db->idate(dol_now() - 3600 + $i) . "', " . ((int) $user->id) . ")";
			$this->assertNotFalse($db->query($sql), (string) $db->lasterror());
		}
	}

	/**
	 * Run a call that must be refused, and return the HTTP code it was refused with.
	 *
	 * @param	callable	$call	The call
	 * @return	int
	 */
	private function refusedWith($call)
	{
		try {
			$call();
		} catch (RestException $e) {
			return (int) $e->getCode();
		}
		$this->fail('The call was not refused');
	}

	/**
	 * @return void
	 */
	public function testStatusesListEveryLabelledCode()
	{
		global $db;

		$api = new EInvoicingApi();
		$statuses = $api->getStatuses();

		$this->assertCount(count(EInvoicing::STATUS_LABEL_KEYS), $statuses);
		$byCode = array_column($statuses, null, 'code');
		$this->assertSame('lifecycle', $byCode[EInvoicing::STATUS_REJECTED]['type']);
		$this->assertSame('internal', $byCode[EInvoicing::STATUS_GENERATED]['type']);
		$this->assertSame((new EInvoicing($db))->getStatusLabel(EInvoicing::STATUS_PAID), $byCode[EInvoicing::STATUS_PAID]['label']);
	}

	/**
	 * @return void
	 */
	public function testSystemStatusNeverExposesTheToken()
	{
		$api = new EInvoicingApi();
		$status = $api->getSystemStatus();

		foreach (array('module', 'configured', 'mode', 'access_point', 'protocol', 'company', 'synchronization', 'remote_check') as $key) {
			$this->assertArrayHasKey($key, $status);
		}
		$this->assertTrue($status['module']['enabled']);
		$this->assertSame(array('stored', 'expired', 'expires_at'), array_keys($status['access_point']['token']));
		$this->assertNull($status['remote_check'], 'The Access Point is only called when asked');
		$this->assertIsInt($status['synchronization']['pending_flows']);
	}

	/**
	 * @return void
	 */
	public function testRemoteCheckNeedsTheWritePermission()
	{
		$api = new EInvoicingApi();

		$this->assertSame(403, $this->refusedWith(function () use ($api) {
			$api->getSystemStatus(1);
		}));
	}

	/**
	 * @return void
	 */
	public function testEveryRouteNeedsTheReadPermission()
	{
		DolibarrApiAccess::$user = $this->makeApiUser(false, false, true);
		$api = new EInvoicingApi();

		$this->assertSame(403, $this->refusedWith(function () use ($api) {
			$api->getSystemStatus();
		}));
		$this->assertSame(403, $this->refusedWith(function () use ($api) {
			$api->getStatuses();
		}));
		$this->assertSame(403, $this->refusedWith(function () use ($api) {
			$api->getInvoiceStatus(1);
		}));
		$this->assertSame(403, $this->refusedWith(function () use ($api) {
			$api->getSupplierInvoiceLifecycle(1);
		}));
	}

	/**
	 * The e-invoicing permission alone does not open an invoice the user may not read.
	 *
	 * @return void
	 */
	public function testInvoiceNeedsTheInvoicePermission()
	{
		$invoiceId = $this->firstInvoiceId('facture');
		DolibarrApiAccess::$user = $this->makeApiUser(true, false, false);
		$api = new EInvoicingApi();

		$this->assertSame(403, $this->refusedWith(function () use ($api, $invoiceId) {
			$api->getInvoiceStatus($invoiceId);
		}));
	}

	/**
	 * @return void
	 */
	public function testUnknownInvoiceIsNotFound()
	{
		$api = new EInvoicingApi();

		$this->assertSame(404, $this->refusedWith(function () use ($api) {
			$api->getInvoiceStatus(999999042);
		}));
		$this->assertSame(404, $this->refusedWith(function () use ($api) {
			$api->getSupplierInvoiceStatus(999999042);
		}));
	}

	/**
	 * A customer invoice rejected by the buyer's AP: the status names that AP, and the history keeps both steps.
	 *
	 * @return void
	 */
	public function testCustomerInvoiceStatusAndLifecycle()
	{
		$invoiceId = $this->firstInvoiceId('facture');
		$this->writeHistory($invoiceId, 'facture', EInvoicing::STATUS_REJECTED, array(
			array('direction' => 'IN', 'status' => EInvoicing::STATUS_DEPOSITED, 'message' => 'Deposited'),
			array('direction' => 'IN', 'status' => EInvoicing::STATUS_REJECTED, 'message' => 'Unknown address', 'reason' => 'DEST_INC', 'roles' => 'SE,BY'),
		));

		$api = new EInvoicingApi();
		$status = $api->getInvoiceStatus($invoiceId);

		$this->assertSame($invoiceId, $status['id']);
		$this->assertSame(EInvoicing::STATUS_REJECTED, $status['status']['code']);
		$this->assertStringNotContainsString('<', $status['status']['label']);
		$this->assertSame('DEST_INC', $status['reason']['code']);
		$this->assertSame('flow-api-test', $status['flow_id']);
		$this->assertTrue($status['ever_transmitted']);
		$this->assertSame('Unknown address', $status['last_lifecycle_message']['status_message']);
		$this->assertSame('SE,BY', $status['last_lifecycle_message']['recipient_roles']);

		$lifecycle = $api->getInvoiceLifecycle($invoiceId);
		$this->assertCount(2, $lifecycle);
		$this->assertSame(array(EInvoicing::STATUS_DEPOSITED, EInvoicing::STATUS_REJECTED), array_column($lifecycle, 'status_code'), 'Oldest first');
		$this->assertSame($status['status']['label'], $lifecycle[1]['status_label']);
	}

	/**
	 * A received supplier invoice we approved, the approval still pending at our AP: the current status stays the
	 * last one the AP accepted, the pending one is reported beside it.
	 *
	 * @return void
	 */
	public function testSupplierInvoiceReportsThePendingStatusWeSent()
	{
		$invoiceId = $this->firstInvoiceId('facture_fourn');
		$this->writeHistory($invoiceId, 'invoice_supplier', EInvoicing::STATUS_DEPOSITED, array(
			array('direction' => 'IN', 'status' => EInvoicing::STATUS_AVAILABLE, 'message' => 'Available'),
			array('direction' => 'OUT', 'status' => EInvoicing::STATUS_APPROVED, 'validation' => 'Pending'),
		));

		$api = new EInvoicingApi();
		$status = $api->getSupplierInvoiceStatus($invoiceId);

		$this->assertTrue($status['received']);
		$this->assertSame('flow-api-test', $status['flow_id']);
		$this->assertSame(EInvoicing::STATUS_AVAILABLE, $status['status']['code']);
		$this->assertSame('Available', $status['status_message']);
		$this->assertIsArray($status['last_sent_status']);
		$this->assertSame(EInvoicing::STATUS_APPROVED, $status['last_sent_status']['status_code']);
		$this->assertSame('Pending', $status['last_sent_status']['validation_status']);

		$this->assertCount(2, $api->getSupplierInvoiceLifecycle($invoiceId));
	}
}
