#!/usr/bin/env bash
set -Eeuo pipefail
export LC_ALL=C
cd /var/www/cofrac2

# The initial capture started at 11:56:05 in Paris. Apache may log in UTC.
shopt -s nullglob
logs=(/var/log/apache2/*cofrac*access*.log /var/log/apache2/*cofrac*access*.log.1)
if ((${#logs[@]} == 0)); then echo 'journal_apache_introuvable'; exit 0; fi
matches=$(
    tail -q -c 4194304 -- "${logs[@]}" | awk -F '"' '
        $1 ~ /\[11\/Dec\/2026:(10:5[67]:[0-5][0-9] \+0000|11:5[67]:[0-5][0-9] \+0100)\] / &&
        $2 ~ /^GET \/espace-client\/documents\/[1-9][0-9]*(\?[^ ]*)? HTTP\// && $3 ~ /^ 200 [1-9][0-9]* / {
            id=$2; sub(/.*\/documents\//,"",id); sub(/[^0-9].*/,"",id);
            split($3, fields, " "); print id,fields[2]
        }' | sort -u
)
if [[ -z "$matches" ]]; then echo 'aucun_telechargement_retrouve_dans_la_fenetre'; exit 0; fi
if [[ "$matches" == *$'\n'* ]]; then echo 'plusieurs_telechargements_correspondent_mesure_non_attribuable'; exit 0; fi
read -r id bytes <<< "$matches"
[[ "$id" =~ ^[1-9][0-9]*$ && "$bytes" =~ ^[1-9][0-9]*$ ]]

timeout 32s runuser -u cofrac2-app -- env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin HOME=/var/lib/cofrac2-app php8.4 -- "$id" "$bytes" <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$stored = App\Models\DossierDocument::query()->whereKey($argv[1])->value('path');
$disk = Illuminate\Support\Facades\Storage::disk('local');
$root = realpath($disk->path(''));
$path = is_string($stored) && !str_contains($stored, "\0") ? realpath($disk->path($stored)) : false;
if (!$root || !$path || !str_starts_with($path, rtrim($root, '/').'/') || !is_file($path) || !is_readable($path)) {
    echo "fichier_original_indisponible\n";
    exit;
}
$size = filesize($path);
$sent = (int) $argv[2];
$blocks = min(32, (int) ceil($size / 1048576));
if ($blocks < 1) {
    echo "fichier_original_vide\n";
    exit;
}
$report = ['taille_octets' => $size, 'octets_servis_apache' => $sent, 'taille_historique_identique' => $size === $sent,
    'echantillon_octets' => min($size, $blocks * 1048576)];
foreach (['lecture_directe' => ['iflag=direct'], 'lecture_normale' => []] as $label => $flags) {
    $start = hrtime(true);
    $job = proc_open(['timeout', '12s', 'ionice', '-c3', 'nice', '-n', '19', 'dd', 'if='.$path,
        'of=/dev/null', 'bs=1M', 'count='.$blocks, 'status=none', ...$flags],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
    $exit = is_resource($job) ? proc_close($job) : 1;
    $report[$label] = ['ms' => (int) round((hrtime(true) - $start) / 1e6), 'exit' => $exit];
}
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), "\n";
PHP
