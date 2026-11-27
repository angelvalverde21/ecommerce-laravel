<?php
// Read source data; all writes go to an isolated restoration of the hosting backup.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$root = dirname(__DIR__, 2);
if (in_array($argv[1] ?? '', ['build', 'finish'], true) && !class_exists('ZipArchive')) throw new RuntimeException('Run PHP with -d extension=zip to package attachments.');
$source = $root.'/database/data/tecnoplanet_sorelle_hosting_27_11_2026.sql';
$config = config('database.connections.'.config('database.default'));
if (!in_array($config['host'] ?? '', ['localhost', '127.0.0.1', '::1'], true)) throw new RuntimeException('Local database required.');
$original = file_get_contents($source);
if (preg_match('/^\s*(?:USE\s|(?:CREATE|DROP)\s+DATABASE\s|DELIMITER\s)/mi', $original)) throw new RuntimeException('Unexpected database context.');
$directory = $root.'/database/data/.hosting-orders-2026-11-27';
if (!is_dir($directory)) mkdir($directory, 0700, true);
$statePath = $directory.'/state.json';
$local = DB::connection();
function client(string $program, string $database, ?string $input, string $output, string $label, array $options = []): void {
    global $config, $directory;
    if (!preg_match('/^erp_hosting_orders_20261127_[a-z0-9_]+$/D', $database) || $database === $config['database']) throw new RuntimeException('Isolated target required.');
    $command = array_merge(['C:/xampp/mysql/bin/'.$program.'.exe', '--no-defaults', '--protocol=tcp', '--host='.$config['host'], '--port='.($config['port'] ?? 3306), '--user='.$config['username'], '--default-character-set=utf8mb4'], $options, [$database]);
    $p = proc_open($command, [0 => $input ? ['file', $input, 'r'] : ['pipe', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $directory.'/'.$label.'.err', 'w']], $pipes, null, array_merge(getenv(), ['MYSQL_PWD' => (string) ($config['password'] ?? '')]));
    if (!is_resource($p)) throw new RuntimeException('Cannot start client.');
    if (!$input) fclose($pipes[0]);
    if (proc_close($p) !== 0) throw new RuntimeException('SQL failed: '.$label.'; see private error log.');
}
if (($argv[1] ?? 'inspect') === 'inspect') {
    $database = 'erp_hosting_orders_20261127_'.bin2hex(random_bytes(4));
    $local->statement('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    client('mysql', $database, $source, $directory.'/restore.out', 'restore');
    file_put_contents($statePath, json_encode(['database' => $database, 'source_sha256' => hash_file('sha256', $source)], JSON_PRETTY_PRINT));
}
$state = json_decode(file_get_contents($statePath), true, 512, JSON_THROW_ON_ERROR);
if ($state['source_sha256'] !== hash_file('sha256', $source)) throw new RuntimeException('Hosting source changed.');
$database = $state['database'];
config(['database.connections.hosting_orders_copy' => array_merge($config, ['database' => $database])]);
$host = DB::connection('hosting_orders_copy');
$tables = array_values(array_filter(array_map(fn ($row) => array_values((array) $row)[0], $local->select('SHOW TABLES')), fn ($t) => str_starts_with($t, 'import_shopify_')));
$counts = []; $differences = [];
foreach ($tables as $table) {
    $exists = $host->getSchemaBuilder()->hasTable($table);
    $counts[$table] = ['local' => $local->table($table)->count(), 'hosting' => $exists ? $host->table($table)->count() : null];
    if (!$exists || $local->getSchemaBuilder()->getColumnListing($table) !== $host->getSchemaBuilder()->getColumnListing($table)) $differences[] = $table;
}
$report = ['source_sha256' => $state['source_sha256'], 'database' => $database, 'counts' => $counts, 'schema_differences' => $differences,
    'runs' => $local->table('import_shopify_runs')->get(['id', 'store_id', 'status', 'completed_at'])->all(),
    'local_downloaded_attachments' => $local->table('import_shopify_event_attachments')->where('status', 'downloaded')->count(),
    'local_attachment_bytes' => $local->table('import_shopify_event_attachments')->sum('bytes')];
file_put_contents($directory.'/inspection.json', json_encode($report, JSON_PRETTY_PRINT));
if (($argv[1] ?? 'inspect') === 'inspect') { echo json_encode($report, JSON_PRETTY_PRINT); exit; }
if (($argv[1] ?? '') === 'finish') {
    // Resume packaging only after the original run passed all data checks and reached ZIP creation.
    $log = file_get_contents($root.'/storage/logs/hosting-orders-preparation.log');
    if (str_contains($log, "\0")) $log = mb_convert_encoding($log, 'UTF-8', 'UTF-16LE');
    if (!str_contains($log, 'Class "ZipArchive" not found')) throw new RuntimeException('No verified packaging checkpoint.');
    $patch = $root.'/database/data/tecnoplanet_sorelle_pedidos_importados_2026-11-27.sql';
    $full = $root.'/database/data/tecnoplanet_sorelle_hosting_actualizada_27_11_2026.sql';
    $baseline = fingerprint($host, $tables); $actualImports = fingerprint($host, array_keys($baseline));
    $verifyName = $database.'_verify';
    config(['database.connections.hosting_orders_verify' => array_merge($config, ['database' => $verifyName])]);
    $verify = DB::connection('hosting_orders_verify');
    if (fingerprint($verify, $tables) !== $baseline || fingerprint($verify, array_keys($baseline)) !== $actualImports) throw new RuntimeException('Restored snapshot mismatch.');
    goto package_verified_data;
}
// Build a frozen snapshot in temporary tables; apply only if hosted import rows are an identical subset.
if ($differences) throw new RuntimeException('Import schemas differ; review before copying.');
if ($local->table('import_shopify_runs')->whereNotIn('status', ['completed', 'cancelled'])->exists()) throw new RuntimeException('An import is still active.');
$run = $local->table('import_shopify_runs')->first();
if (!$run || $host->table('stores')->where('id', $run->store_id)->value('slug') !== $local->table('stores')->where('id', $run->store_id)->value('slug')) throw new RuntimeException('Store mismatch.');
foreach ($local->table('import_shopify_runs')->get() as $r) {
    if ($host->table('stores')->where('id', $r->store_id)->value('slug') !== $local->table('stores')->where('id', $r->store_id)->value('slug')) throw new RuntimeException('Store identity mismatch.');
    if ($r->requested_by && !$host->table('users')->where('id', $r->requested_by)->exists()) throw new RuntimeException('Requested user missing from hosted backup.');
}
function fingerprint($db, array $excluded = []): array {
    $result = [];
    foreach ($db->select('SHOW TABLES') as $record) {
        $table = array_values((array) $record)[0];
        if (in_array($table, $excluded, true)) continue;
        $columns = $db->getSchemaBuilder()->getColumnListing($table);
        $hashes = [];
        foreach ($db->table($table)->orderBy($columns[0])->cursor() as $row) $hashes[] = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
        sort($hashes); $result[$table] = ['rows' => count($hashes), 'sha256' => hash('sha256', implode('', $hashes))];
    }
    ksort($result); return $result;
}
$baseline = fingerprint($host, $tables);
$quote = fn ($v) => $v === null ? 'NULL' : $local->getPdo()->quote((string) $v);
$patch = $root.'/database/data/tecnoplanet_sorelle_pedidos_importados_2026-11-27.sql';
$out = fopen($patch, 'wb');
fwrite($out, "-- Imported Shopify snapshot only. No orders/catalog/inventory/credentials changes.\n-- Refuses to merge conflicting import data. Safe to repeat on the same snapshot.\nSET NAMES utf8mb4;\nSET @copy_previous_sql_mode = @@SQL_MODE;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\nSET @copy_orders_ok = 1;\n");
$columnsByTable = [];
$local->beginTransaction();
try {
    foreach ($tables as $table) {
        $columns = array_map(fn ($c) => $c->Field, array_filter($local->select('SHOW COLUMNS FROM `'.$table.'`'), fn ($c) => !str_contains($c->Extra, 'GENERATED')));
        $columnsByTable[$table] = $columns;
        $temp = '_transfer_'.$table;
        fwrite($out, 'CREATE TEMPORARY TABLE `'.$temp.'` LIKE `'.$table."`;\n");
        $names = implode(',', array_map(fn ($c) => '`'.$c.'`', $columns));
        $local->table($table)->orderBy('id')->chunkById(100, function ($rows) use ($out, $temp, $names, $columns, $quote) {
            $values = [];
            foreach ($rows as $r) $values[] = '('.implode(',', array_map(fn ($c) => $quote($r->$c), $columns)).')';
            if ($values) fwrite($out, 'INSERT INTO `'.$temp.'` ('.$names.") VALUES\n".implode(",\n", $values).";\n");
        });
        $equal = implode(' AND ', array_map(fn ($c) => 'BINARY h.`'.$c.'` <=> BINARY s.`'.$c.'`', $columns));
        fwrite($out, 'SET @copy_orders_ok = @copy_orders_ok AND NOT EXISTS (SELECT 1 FROM `'.$table.'` h LEFT JOIN `'.$temp.'` s ON s.id = h.id WHERE s.id IS NULL OR NOT ('.$equal."));\n");
    }
    $local->commit();
} catch (Throwable $e) { $local->rollBack(); fclose($out); throw $e; }
$sourceFingerprint = fingerprint($local, array_values(array_diff(array_keys(fingerprint($local)), $tables)));
// Generated columns are deterministic; the full staged snapshot must remain frozen during preparation.
$insertOrder = array_merge(['import_shopify_runs'], array_values(array_diff($tables, ['import_shopify_runs'])));
fwrite($out, "START TRANSACTION;\n");
fwrite($out, 'SET @copy_orders_ok = @copy_orders_ok AND (SELECT COUNT(*) FROM stores WHERE id = '.(int) $run->store_id.' AND slug = '.$quote($local->table('stores')->where('id', $run->store_id)->value('slug')).") = 1;\n");
foreach ($insertOrder as $table) {
    $names = implode(',', array_map(fn ($c) => '`'.$c.'`', $columnsByTable[$table]));
    $select = implode(',', array_map(fn ($c) => 's.`'.$c.'`', $columnsByTable[$table]));
    fwrite($out, 'INSERT INTO `'.$table.'` ('.$names.') SELECT '.$select.' FROM `_transfer_'.$table.'` s WHERE @copy_orders_ok = 1 AND NOT EXISTS (SELECT 1 FROM `'.$table."` h WHERE h.id = s.id);\n");
}
fwrite($out, "COMMIT;\nSET SQL_MODE = @copy_previous_sql_mode;\nSELECT IF(@copy_orders_ok = 1, 'APLICADO: pedidos importados actualizados', 'NO APLICADO: existen datos distintos en importaciones; no se modificaron') AS resultado;\n");
foreach ($tables as $table) fwrite($out, 'DROP TEMPORARY TABLE `_transfer_'.$table."`;\n");
fclose($out);
client('mysql', $database, $patch, $directory.'/apply.out', 'apply');
if (!str_contains(file_get_contents($directory.'/apply.out'), 'APLICADO: pedidos')) throw new RuntimeException('Patch rejected hosting snapshot.');
if (fingerprint($host, $tables) !== $baseline) throw new RuntimeException('Unrelated hosted data changed.');
$actualImports = fingerprint($host, array_keys($baseline));
if ($actualImports !== $sourceFingerprint) throw new RuntimeException('Staging snapshot verification failed.');
client('mysql', $database, $patch, $directory.'/repeat.out', 'repeat');
if (fingerprint($host, array_keys($baseline)) !== $actualImports || fingerprint($host, $tables) !== $baseline) throw new RuntimeException('Repeat verification failed.');
$full = $root.'/database/data/tecnoplanet_sorelle_hosting_actualizada_27_11_2026.sql';
client('mysqldump', $database, null, $full, 'export', ['--single-transaction', '--skip-lock-tables', '--skip-comments', '--hex-blob']);
$verifyName = $database.'_verify';
$local->statement('CREATE DATABASE `'.$verifyName.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
client('mysql', $verifyName, $full, $directory.'/verify-restore.out', 'verify-restore');
config(['database.connections.hosting_orders_verify' => array_merge($config, ['database' => $verifyName])]);
$verify = DB::connection('hosting_orders_verify');
if (fingerprint($verify, $tables) !== $baseline || fingerprint($verify, array_keys($baseline)) !== $actualImports) throw new RuntimeException('Full export restore mismatch.');
package_verified_data:
// Include actual attachment files with paths relative to the Laravel application root.
$zipPath = $root.'/database/data/adjuntos_pedidos_importados_2026-11-27.zip';
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot create attachments archive.');
$attachmentCount = 0;
foreach ($local->table('import_shopify_event_attachments')->where('status', 'downloaded')->get() as $attachment) {
    $disk = config('filesystems.disks.'.$attachment->disk);
    if (($disk['driver'] ?? '') !== 'local') throw new RuntimeException('Attachment disk is not local.');
    $path = realpath($disk['root'].'/'.$attachment->local_path);
    $diskRoot = realpath($disk['root']);
    if (!$path || !$diskRoot || !str_starts_with(strtolower(str_replace('\\', '/', $path)), strtolower(str_replace('\\', '/', $diskRoot)).'/')) throw new RuntimeException('Missing or unsafe attachment.');
    if (hash_file('sha256', $path) !== $attachment->sha256) throw new RuntimeException('Attachment checksum mismatch.');
    $relative = str_replace('\\', '/', substr($path, strlen(realpath($root)) + 1));
    if (!str_starts_with($relative, 'storage/')) throw new RuntimeException('Attachment outside storage.');
    $zip->addFile($path, $relative); $attachmentCount++;
}
$zip->close();
foreach ([$patch, $full] as $file) {
    $in = fopen($file, 'rb'); $gz = gzopen($file.'.gz', 'wb6');
    while (!feof($in)) gzwrite($gz, fread($in, 1048576));
    fclose($in); gzclose($gz);
}
DB::setDefaultConnection('hosting_orders_copy');
$sales = app(\App\Services\Collections\CollectionSalesReport::class)->forCollection(\App\Models\Collection::findOrFail(1));
DB::setDefaultConnection($local->getName());
$linksMatch = true;
foreach ($local->table('variants')->whereNotNull('shopify_variant_id')->get(['id', 'product_id', 'shopify_variant_id']) as $v) {
    $hv = $host->table('variants')->where('id', $v->id)->first(['product_id', 'shopify_variant_id']);
    if (!$hv || $hv->product_id != $v->product_id || $hv->shopify_variant_id !== $v->shopify_variant_id) $linksMatch = false;
}
$report = [...$report, 'success' => true, 'unrelated_data_preserved' => true, 'repeat_apply_verified' => true, 'full_restore_verified' => true,
    'catalog_links_match_local' => $linksMatch, 'attachments_verified' => $attachmentCount, 'sales_on_hosting_copy' => $sales['summary'],
    'sales_period' => $sales['filters'], 'files' => []];
foreach ([$patch, $patch.'.gz', $full, $full.'.gz', $zipPath] as $file) $report['files'][] = ['path' => $file, 'bytes' => filesize($file), 'sha256' => hash_file('sha256', $file)];
if (hash_file('sha256', $source) !== $state['source_sha256']) throw new RuntimeException('Original source modified.');
file_put_contents($root.'/database/data/tecnoplanet_sorelle_pedidos_validacion_2026-11-27.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo json_encode(['success' => true, 'attachments' => $attachmentCount, 'sales' => $sales['summary'], 'catalog_links_match_local' => $linksMatch, 'files' => $report['files']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
