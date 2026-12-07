<?php
declare(strict_types=1);

/*
 * Command-line only, read-only: prints what public open-data services return to this server,
 * so a county source can be configured against what the server really sees.
 *   php bin/probe.php            every URL in bin/probe-urls.txt
 * An ArcGIS directory (…/rest/services or a folder) lists its services; a service lists its layers
 * with their fields and one sample row; any other URL prints the start of its body.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/src/bootstrap.php';

$get = static function (string $url): array {
    $r = App\Http::get($url, [], 25);
    return [$r['status'], (string) ($r['body'] ?? ''), $r['error'] ?? null, $r['ms']];
};
$lines = file(__DIR__ . '/probe-urls.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
foreach ($lines as $url) {
    $url = trim($url);
    if ($url === '' || $url[0] === '#') {
        continue;
    }
    // "search <words>": the public ArcGIS Online catalog — to find a county's own layers.
    if (str_starts_with($url, 'search ')) {
        $q = trim(substr($url, 7));
        [$st, $body, $err, $ms] = $get('https://www.arcgis.com/sharing/rest/search?' . http_build_query(['q' => $q, 'f' => 'json', 'num' => 25]));
        echo "\n### search \"$q\" -> " . ($st ?: 'no answer ' . $err) . " {$ms}ms\n";
        foreach ((array) (json_decode($body, true)['results'] ?? []) as $r) {
            if (empty($r['url']) || !in_array($r['type'] ?? '', ['Feature Service', 'Map Service', 'Table'], true)) {
                continue;
            }
            echo '   ' . $r['title'] . ' | ' . $r['type'] . ' | ' . ($r['owner'] ?? '') . ' | ' . $r['url'] . "\n";
        }
        continue;
    }
    // "item <words>": the catalog entry's own description (field meanings, codes, update schedule).
    if (str_starts_with($url, 'item ')) {
        $q = trim(substr($url, 5));
        [$st, $body] = $get('https://www.arcgis.com/sharing/rest/search?' . http_build_query(['q' => $q, 'f' => 'json', 'num' => 1]));
        $it = json_decode($body, true)['results'][0] ?? null;
        echo "\n### item \"$q\" -> " . ($it ? $it['id'] . ' | ' . $it['title'] . ' | ' . $it['owner'] . ' | modified ' . gmdate('Y-m-d', (int) ($it['modified'] / 1000)) : 'none') . "\n";
        if ($it) {
            [, $d] = $get('https://www.arcgis.com/sharing/rest/content/items/' . $it['id'] . '?f=json');
            $d = json_decode($d, true) ?: [];
            $txt = static fn ($h) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace(['<br', '<p', '<li'], ["\n<br", "\n<p", "\n<li"], (string) $h)))) ?? '');
            echo '   snippet: ' . $txt($d['snippet'] ?? '') . "\n   description: " . mb_substr($txt($d['description'] ?? ''), 0, 6000)
                . "\n   access: " . mb_substr($txt($d['licenseInfo'] ?? ''), 0, 800) . "\n";
        }
        continue;
    }
    // "field <layer url> <A,B>": those fields' definitions (type, alias, coded-value domain).
    if (str_starts_with($url, 'field ')) {
        [, $lu, $names] = array_pad(explode(' ', $url, 3), 3, '');
        [, $body] = $get($lu . '?f=json');
        echo "\n### fields of $lu\n";
        foreach ((array) (json_decode($body, true)['fields'] ?? []) as $f) {
            if (in_array($f['name'], explode(',', $names), true)) {
                echo '   ' . json_encode($f) . "\n";
            }
        }
        continue;
    }
    $namesOnly = str_starts_with($url, 'names ');
    $url = $namesOnly ? substr($url, 6) : $url;
    $isArc = str_contains($url, '/rest/services') && !str_contains($url, '/query');
    $u = $isArc ? $url . (str_contains($url, '?') ? '&' : '?') . 'f=json' : $url;
    [$st, $body, $err, $ms] = $get($u);
    echo "\n### $url -> " . ($st ?: 'no answer ' . $err) . " {$ms}ms\n";
    $d = json_decode($body, true);
    if (!$isArc || !is_array($d)) {
        echo '   ' . mb_substr(preg_replace('/\s+/', ' ', $body) ?? '', 0, 2500) . "\n";
        continue;
    }
    if (isset($d['services']) || isset($d['folders'])) {
        echo '   folders: ' . implode(', ', (array) ($d['folders'] ?? [])) . "\n";
        foreach ((array) ($d['services'] ?? []) as $s) {
            echo '   service ' . $s['name'] . ' ' . $s['type'] . "\n";
        }
        continue;
    }
    $layers = array_merge((array) ($d['layers'] ?? []), (array) ($d['tables'] ?? []));
    if ($namesOnly) {
        echo '   ' . implode(' | ', array_map(static fn ($t) => $t['id'] . ' ' . $t['name'], $layers)) . "\n";
        continue;
    }
    if (isset($d['fields'])) {
        $layers = [$d + ['id' => '']];
        $url = preg_replace('#/\d+$#', '', $url);
    }
    foreach ($layers as $t) {
        $lu = $url . '/' . $t['id'];
        $info = isset($t['fields']) ? $t : (json_decode($get($lu . '?f=json')[1], true) ?: []);
        echo "== {$t['id']} {$t['name']} geom=" . ($info['geometryType'] ?? '-') . ' max=' . ($info['maxRecordCount'] ?? '?') . "\n   ";
        echo implode(' ', array_map(static fn ($f) => $f['name'], (array) ($info['fields'] ?? []))) . "\n";
        if (!empty($info['fields']) && count($layers) <= 25) {
            $q = json_decode($get($lu . '/query?where=1%3D1&outFields=*&returnGeometry=false&resultRecordCount=1&f=json')[1], true);
            $row = $q['features'][0]['attributes'] ?? ($q['error']['message'] ?? null);
            echo '   sample ' . mb_substr((string) json_encode($row), 0, 1500) . "\n";
        }
    }
}
