<?php

namespace App\Services\Mymar;

use Cofrac2\Deploy\Mymar\MymarDocumentFailure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class MymarDocumentRelay
{
    public const PORT = 19849;

    public function catalogue(string $token, int $rdv, int $technician): array
    {
        $response = $this->get($token, $rdv, $technician);
        $body = $response->toPsrResponse()->getBody();
        try {
            if ($response->header('Content-Type') !== 'application/json' || ! is_resource($stream = $body->detach())) {
                throw new RuntimeException('mymar.invalid_document_catalogue');
            }
            try {
                $json = stream_get_contents($stream, 1_048_577);
                if ($json === false || strlen($json) > 1_048_576) {
                    throw new RuntimeException('mymar.invalid_document_catalogue');
                }
            } finally {
                fclose($stream);
            }
            $catalogue = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
            if (($catalogue['format'] ?? null) !== 'cofrac.mymar-document-catalogue' || ($catalogue['version'] ?? null) !== 1
                || ($catalogue['rdv_id'] ?? null) !== $rdv || ($catalogue['technician_id'] ?? null) !== $technician
                || ! is_array($catalogue['documents'] ?? null) || ! array_is_list($catalogue['documents']) || count($catalogue['documents']) > 200) {
                throw new RuntimeException('mymar.invalid_document_catalogue');
            }

            return $catalogue;
        } finally {
            $body->close();
        }
    }

    public function open(string $token, int $rdv, int $technician, int $document): array
    {
        $response = $this->get($token, $rdv, $technician, $document);
        $body = $response->toPsrResponse()->getBody();
        // Apache may strip the FastCGI Content-Length header.
        $length = $response->header('X-Mymar-Document-Bytes');
        if ($response->header('Content-Type') !== 'application/pdf' || ! preg_match('/^[1-9][0-9]{0,9}$/D', $length)
            || ($bytes = (int) $length) < 8 || $bytes > MymarVt2Command::MAXIMUM_BYTES || ! is_resource($stream = $body->detach())) {
            $body->close();
            throw new RuntimeException('mymar.invalid_document_download');
        }

        return ['stream' => $stream, 'bytes' => $bytes];
    }

    private function get(string $token, int $rdv, int $technician, ?int $document = null): Response
    {
        require_once base_path('tools/deploy/mymar/documents/MymarDocumentFailure.php');
        $path = '/v1/documents/'.$technician.'/'.$rdv.($document === null ? '' : '/'.$document);
        $response = Http::withToken($token)->connectTimeout(2)->timeout(20)->withOptions([
            'stream' => true,
            'read_timeout' => 20,
            'allow_redirects' => false,
            'proxy' => '',
            'decode_content' => false,
        ])->get('http://127.0.0.1:'.self::PORT.$path);

        if ($response->status() !== 200) {
            $response->toPsrResponse()->getBody()->close();
            if ($response->status() === 404) {
                throw new MymarDocumentFailure('documents_file_unavailable', 404);
            }
            throw new RuntimeException('mymar.document_relay_unavailable');
        }

        return $response;
    }
}
