<?php
/**
 * Serveur de capture : enregistre la charge utile EXACTE recue par OSAT.
 *
 * Usage : php scripts/capture_osat_payload.php [port] [fichier]
 * Repond un JSON minimal pour ne pas bloquer le proxy.
 */
$port = (int) ($argv[1] ?? 8898);
$fichier = $argv[2] ?? __DIR__ . '/../.osat_capture.json';

$body = file_get_contents('php://input');
$headers = function_exists('getallheaders') ? getallheaders() : [];

$enregistrement = [
    'recu_le'         => date('c'),
    'method'           => $_SERVER['REQUEST_METHOD'] ?? null,
    'uri'              => $_SERVER['REQUEST_URI'] ?? null,
    'content_type'     => $headers['Content-Type'] ?? null,
    'body_len'         => strlen((string) $body),
    'body'             => $body,
    'cles_json'        => array_keys(json_decode((string) $body, true) ?: []),
];

file_put_contents(
    $fichier,
    json_encode($enregistrement, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    FILE_APPEND
);

header('Content-Type: application/json');
echo json_encode([
    'success' => true,
    'data'    => [
        'total'     => '0.00',
        'vtotal'    => '0.00',
        'invoice_number' => 'CAPTURE-TEST',
        'dateDGI'   => date('c'),
        'qrCode'    => '',
        'codeDEFDGI' => 'CAPTURE',
        'counters'  => '0',
        'nim'       => '0',
        'isf'       => 'CAPTURE',
    ],
]);
