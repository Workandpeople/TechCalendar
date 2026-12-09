<?php

declare(strict_types=1);
use Cofrac2\Deploy\ProductionAssetUpdate;

// Root-only preflight; no Laravel bootstrap, source database or shared MySQL credentials.
umask(0077);
ini_set('display_errors', '0');
try {
    $app = '/var/www/cofrac2';
    $pinnedStdin = __FILE__ === 'Standard input code';
    if (PHP_SAPI !== 'cli' || ! function_exists('posix_geteuid') || posix_geteuid() !== 0
        || explode('.', gethostname())[0] !== 'ns365601' || $argc !== 6 || $argv[1] !== '--check'
        || (! $pinnedStdin && realpath(__FILE__) !== $app.'/tools/deploy/update-production-release.php')) {
        throw new RuntimeException('Controle reserve au serveur de production V2.');
    }
    require $app.'/vendor/autoload.php';
    if (! class_exists(ZipArchive::class)) {
        throw new RuntimeException('Extension PHP ZIP requise pour les archives de rapports. Aucun service ferme.');
    }
    require $app.'/tools/deploy/lib/ProductionAssetUpdate.php';
    $bundle = new ProductionAssetUpdate($argv[2], $argv[3]);
    $prepared = json_decode(file_get_contents('/var/lib/cofrac2-production/RUNTIME-PREPARED.json'), true, 32, JSON_THROW_ON_ERROR);
    if ($bundle->manifest['revision'] !== $argv[4] || $bundle->manifest['from_revision'] !== ($prepared['revision'] ?? null)
        || ! hash_equals($prepared['env_sha256'] ?? '', hash_file('sha256', $app.'/.env'))) {
        throw new RuntimeException('Revision du code, base du paquet ou configuration preparee differente.');
    }
    $env = Dotenv\Dotenv::parse(file_get_contents($app.'/.env'));
    $mailEnabled = match ($env['MAIL_DELIVERY_ENABLED'] ?? null) {
        'true' => true,
        'false' => false,
        default => throw new RuntimeException('Verrou mail explicite requis.'),
    };
    foreach (['DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_DATABASE' => 'cofrac2production',
        'DB_USERNAME' => 'cofrac2_app', 'DB_URL' => '', 'DB_SOCKET' => '', 'APP_ENV' => 'production', 'APP_DEBUG' => 'false',
        'MAIL_MAILER' => $mailEnabled ? 'smtp' : 'log', 'SMSFACTOR_ENABLED' => 'false', 'SMSFACTOR_MODE' => 'simulate', 'CAPCEE_ENABLED' => 'false'] as $key => $value) {
        if (($env[$key] ?? null) !== $value) {
            throw new RuntimeException('Configuration de recette V2 modifiee : '.$key);
        }
    }
    $db = new PDO('mysql:host=127.0.0.1;port=3306;dbname=cofrac2production;charset=utf8mb4', 'cofrac2_app', $env['DB_PASSWORD'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    $grants = $db->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'cofrac2production' || count($grants) !== 2
        || count(array_filter($grants, fn ($grant) => str_starts_with($grant, 'GRANT ALL PRIVILEGES ON `cofrac2production`.* TO '))) !== 1
        || count(array_filter($grants, fn ($grant) => str_starts_with($grant, 'GRANT USAGE ON *.* TO '))) !== 1
        || str_contains(implode("\n", $grants), 'WITH GRANT OPTION')) {
        throw new RuntimeException('Compte SQL non limite a la base V2.');
    }
    foreach ($db->query('SELECT ENGINE,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()') as $table) {
        if ($table['ENGINE'] !== 'InnoDB' || $table['TABLE_TYPE'] !== 'BASE TABLE') {
            throw new RuntimeException('Moteur ou objet SQL inattendu dans la V2.');
        }
    }
    $applied = $db->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
    $expected = array_map(fn ($file) => basename($file, '.php'), glob($app.'/database/migrations/*.php'));
    $pending = array_values(array_diff($expected, $applied));
    // Explicitly installed integration journals are known, but must never become automatic migrations.
    $optional = [];
    $journalMigration = '2026_10_31_110000_create_mymar_booking_requests_table';
    $journalPath = $app.'/tools/deploy/mymar/booking/inactive-migrations/'.$journalMigration.'.php';
    $journalApplied = in_array($journalMigration, $applied, true);
    $journalColumns = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mymar_booking_requests'")->fetchAll(PDO::FETCH_COLUMN);
    if ($journalApplied || $journalColumns !== []) {
        $columns = ['id', 'author_id', 'source_dossier_id', 'active_dossier_id', 'cofrac_technician_id', 'reserved_starts_at', 'reserved_ends_at',
            'fingerprint', 'command', 'status', 'reason', 'result', 'claim_id', 'lease_until', 'attempts', 'finished_at', 'created_at', 'updated_at'];
        if (! $journalApplied || realpath($journalPath) !== $journalPath || ! is_file($journalPath)
            || array_diff($columns, $journalColumns) !== [] || array_diff($journalColumns, $columns) !== []) {
            throw new RuntimeException('Journal MAR incoherent avec sa migration explicite. Aucun schema modifie.');
        }
        $indexes = [];
        foreach ($db->query("SELECT INDEX_NAME,NON_UNIQUE,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mymar_booking_requests' ORDER BY INDEX_NAME,SEQ_IN_INDEX") as $index) {
            $indexes[$index['INDEX_NAME']]['columns'][] = $index['COLUMN_NAME'];
            $indexes[$index['INDEX_NAME']]['non_unique'] = (int) $index['NON_UNIQUE'];
        }
        foreach (['PRIMARY' => [['id'], 0], 'mymar_booking_requests_active_dossier_id_unique' => [['active_dossier_id'], 0],
            'mymar_booking_reservation_index' => [['cofrac_technician_id', 'status', 'reserved_starts_at'], 1]] as $name => [$keys, $nonUnique]) {
            if (($indexes[$name]['columns'] ?? null) !== $keys || ($indexes[$name]['non_unique'] ?? null) !== $nonUnique) {
                throw new RuntimeException('Index de protection du journal MAR absent ou incompatible.');
            }
        }
        $optional[] = $journalMigration;
    }
    $allowed = ['2026_10_25_110000_add_reversible_dossier_deletion', '2026_10_25_120000_add_automatic_capcee_reports',
        '2026_10_26_100000_activate_existing_mail_templates', '2026_10_26_110000_add_dossier_inspection_geocode',
        '2026_10_28_140000_add_appointment_planning_window_index', '2026_10_28_200000_create_appointment_mail_deliveries_table',
        '2026_10_29_150000_add_portal_notification_preferences_to_users', '2026_11_05_130000_add_organisation_report_download_naming',
        '2026_11_06_120000_create_lot_report_exports_table', '2026_11_09_200000_create_technician_incidents_table',
        '2026_11_10_120000_add_mymar_technician_incidents', '2026_11_16_120000_add_booking_recalls_to_dossier_operations',
        '2026_11_17_230000_add_global_plus_change_review_to_appointments',
        '2026_11_18_090000_expand_appointment_address_length', '2026_11_27_100000_create_lot_appointment_activities_table',
        '2026_12_01_090000_add_lot_client_tracking', '2026_12_01_090100_add_global_plus_export_to_dossier_operations',
        '2026_12_02_100000_add_global_plus_catalog_mappings', '2026_12_02_130000_create_portal_dossier_processing_table',
        '2026_12_02_170000_add_synthesis_to_lots', '2026_12_03_100000_add_booking_confirmation_template_to_services',
        '2026_12_08_100000_create_mymar_follow_up_notes_table', '2026_12_08_100100_create_mymar_confirmation_deliveries_table',
        '2026_12_09_130000_add_portal_lot_follow_up'];
    if (array_diff($pending, $allowed) !== [] || array_diff($applied, [...$expected, ...$optional]) !== []) {
        throw new RuntimeException('Migrations appliquees ou en attente non reconnues. Aucun schema modifie.');
    }
    if ($db->query('SELECT COUNT(*) FROM dossiers')->fetchColumn() < 1) {
        throw new RuntimeException('Base V2 vide : mise a jour refusee.');
    }
    $freeBytes = disk_free_space('/var/lib/cofrac2-production');
    if ($freeBytes === false || $freeBytes < 5 * 1024 ** 3) {
        throw new RuntimeException('Espace disque libre inferieur a la reserve de 5 Gio.');
    }
    foreach (['TRIGGERS' => 'TRIGGER_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA', 'ROUTINES' => 'ROUTINE_SCHEMA'] as $table => $column) {
        if ((int) $db->query("SELECT COUNT(*) FROM information_schema.$table WHERE $column=DATABASE()")->fetchColumn() !== 0) {
            throw new RuntimeException('Automatisme SQL inattendu.');
        }
    }
    $path = $argv[5];
    if (! preg_match('#^/var/lib/cofrac2-production/release-[A-Za-z0-9_-]+/mysql\.cnf$#D', $path) || file_exists($path) || is_link($path)) {
        throw new RuntimeException('Destination SQL privee inattendue.');
    }
    $escape = fn ($value) => str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '\\n', '\\r'], $value);
    $handle = fopen($path, 'x');
    fwrite($handle, "[client]\nhost=127.0.0.1\nport=3306\nprotocol=tcp\nuser=cofrac2_app\npassword=\"".$escape($env['DB_PASSWORD'])."\"\n");
    fclose($handle);
    echo json_encode(['from_revision' => $prepared['revision'], 'revision' => $argv[4], 'pending_migrations' => $pending,
        'recognized_optional_migrations' => $optional, 'free_disk_bytes' => $freeBytes,
        'asset_probe' => $bundle->assetProbe, 'source_database_read' => false], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $exception) {
    $detail = $exception::class === RuntimeException::class ? ' '.$exception->getMessage() : '';
    fwrite(STDERR, 'STOP : controle de mise a jour refuse ('.$exception::class.').'.$detail.' Aucun secret affiche.'.PHP_EOL);
    exit(1);
}
