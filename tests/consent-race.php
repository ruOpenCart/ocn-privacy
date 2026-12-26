<?php
// Run from the root of a disposable OpenCart installation with OCN Privacy installed.
// Only connection-local temporary tables are used. No customer data is required.
use Opencart\Catalog\Model\Extension\OcnPrivacy\Other\Consent;
use Opencart\System\Engine\Registry;

if (PHP_SAPI !== 'cli') {
	exit;
}

require getcwd() . '/config.php';
require DIR_SYSTEM . 'engine/registry.php';
require DIR_SYSTEM . 'engine/model.php';
require DIR_EXTENSION . 'ocn_privacy/catalog/model/other/consent.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new class extends mysqli {
	public ?Closure $afterMiss = null;

	public function escape(string $value): string {
		return $this->real_escape_string($value);
	}

	public function getLastId(): int {
		return $this->insert_id;
	}

	public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool {
		if (str_starts_with($query, 'CREATE TABLE IF NOT EXISTS ')) {
			$query = 'CREATE TEMPORARY TABLE ' . substr($query, strlen('CREATE TABLE IF NOT EXISTS '));
		}

		$result = parent::query($query, $result_mode);

		if ($result instanceof mysqli_result && !$result->num_rows && $this->afterMiss) {
			// Run the competing lookup and insert between the first read and its write.
			$callback = $this->afterMiss;
			$this->afterMiss = null;
			$callback();
		}

		return $result;
	}
};
$db->real_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$db->set_charset('utf8mb4');

$registry = new Registry();
$registry->set('db', $db);
$registry->set('config', new class {
	public function get(string $key): int {
		return 1;
	}
});
$model = new Consent($registry);
$text = ['information_id' => 5, 'label' => 'Consent', 'title' => 'Test', 'description' => 'First'];
$winner = 0;
$db->afterMiss = function () use ($model, $text, &$winner): void {
	$winner = $model->getConsentTextId($text);
	// Ensure the returned ID is not just the last unrelated insert.
	$model->getConsentTextId(array_replace($text, ['description' => 'Second']));
};
$id = $model->getConsentTextId($text);
$count = $db->query("SELECT COUNT(*) FROM `" . DB_PREFIX . "ocn_consent_text`")->fetch_row()[0];

if (!$winner || $winner !== $id || (int)$count !== 2) {
	throw new RuntimeException('Consent text ID mismatch or duplicate snapshot');
}

echo "Consent race OK\n";
