<?php

declare(strict_types=1);

use App\Services\Mymar\MymarDocumentSettings;
use Cofrac2\Deploy\Mymar\MymarDocumentFailure;
use Cofrac2\Deploy\Mymar\MymarDocumentFiles;
use Cofrac2\Deploy\Mymar\MymarDocumentSource;

ini_set('display_errors', '0');
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$reject = static function (int $status): never {
    http_response_code($status);
    echo '{"error":"document_relay_refused"}';
    exit;
};
$private = static function (string $name, int $maximum): string {
    $directory = '/var/lib/cofrac-mymar-documents-gateway/private';
    $file = $directory.'/'.$name;
    if (realpath($directory) !== $directory || fileowner($directory) !== 0 || (fileperms($directory) & 0777) !== 0750
        || realpath($file) !== $file || ! is_file($file) || fileowner($file) !== 0 || filegroup($file) !== posix_getegid()
        || (fileperms($file) & 0777) !== 0640 || filesize($file) > $maximum) {
        throw new RuntimeException;
    }

    return file_get_contents($file);
};

try {
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:19849') {
        $reject(403);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || ! in_array($_SERVER['CONTENT_LENGTH'] ?? '', ['', '0'], true)) {
        header('Allow: GET');
        $reject(405);
    }
    $token = trim($private('relay-token', 128));
    if (! preg_match('/^[a-f0-9]{64}$/D', $token) || ! hash_equals('Bearer '.$token, $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
        $reject(403);
    }
    if (! preg_match('~^/v1/documents/([1-9][0-9]{0,9})/([1-9][0-9]{0,9})(?:/([1-9][0-9]{0,9}))?$~D', $_SERVER['REQUEST_URI'] ?? '', $route)) {
        $reject(404);
    }
    $technician = (int) $route[1];
    $rdv = (int) $route[2];
    $ids = json_decode($private('technicians.json', 4096), true, 4, JSON_THROW_ON_ERROR);
    if (! is_array($ids) || ! in_array($technician, $ids, true)) {
        $reject(404);
    }

    foreach (['MymarDocumentSettings', 'MymarVt2Command', 'MymarDocumentFailure', 'MymarDocumentPolicy', 'MymarDocumentFiles',
        'MymarDocumentSqlAccess', 'MymarDocumentSource'] as $class) {
        require_once __DIR__.'/'.$class.'.php';
    }
    $config = MymarDocumentSettings::validate(json_decode($private('reader.json', 4096), true, 8, JSON_THROW_ON_ERROR));
    if ($config === null) {
        $reject(503);
    }
    $database = new PDO('mysql:unix_socket=/var/run/mysqld/mysqld.sock;dbname=MYMAR;charset=utf8mb4', $config['username'],
        $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 2]);
    $source = new MymarDocumentSource($database, new MymarDocumentFiles($config['uploads_root']), $ids, 0, enabled: true);

    if (! isset($route[3])) {
        echo json_encode($source->catalogue($rdv, $technician), JSON_THROW_ON_ERROR);
        exit;
    }

    $stream = $source->open($rdv, $technician, (int) $route[3]);
    try {
        $bytes = fstat($stream)['size'];
        header('Content-Type: application/pdf');
        header('Content-Length: '.$bytes);
        header('X-Mymar-Document-Bytes: '.$bytes);
        stream_copy_to_stream($stream, fopen('php://output', 'wb'), $bytes);
    } finally {
        fclose($stream);
    }
} catch (MymarDocumentFailure $error) {
    $reject($error->httpStatus === 404 ? 404 : 503);
} catch (Throwable) {
    $reject(503);
}
