<?php
// A stand-in for Microsoft Graph and Google Drive, for the browser tests only. Run: php -S 127.0.0.1:8095 stub-drives.php
require __DIR__ . '/../../scripts/pdf-lib.php';

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$query = $_GET;
$json = function ($data, int $status = 200) { http_response_code($status); header('Content-Type: application/json'); echo json_encode($data); exit; };
$pdf = fn ($title) => make_pdf($title, [['Stub precedent text.']]);

// id => [name, parent, type]  (type: folder | pdf | docx | gdoc | other)
$ms = ['ROOT01' => ['Precedents', null, 'folder'], 'SUB01' => ['Contracts', 'ROOT01', 'folder'], 'NDA01' => ['Mutual NDA.docx', 'ROOT01', 'docx'],
       'DEEP01' => ['Supply agreement.pdf', 'SUB01', 'pdf'], 'OUT01' => ['Private.pdf', 'ELSEWHERE', 'pdf']];
$g = ['GROOT1234' => ['Precedents', null, 'folder'], 'GSUB12345' => ['Letters', 'GROOT1234', 'folder'], 'GDOC12345' => ['Engagement letter', 'GSUB12345', 'gdoc'],
      'GPDF12345' => ['Standard terms.pdf', 'GROOT1234', 'pdf'], 'GOLD12345' => ['Budget.xlsx', 'GROOT1234', 'xlsx'], 'GOUT12345' => ['Private', 'ELSEWHERE', 'pdf']];
$msPath = function ($id) use ($ms) {
    $parts = [];
    for ($p = $ms[$id][1]; $p && isset($ms[$p]); $p = $ms[$p][1]) { array_unshift($parts, $ms[$p][0]); }
    return '/drives/d1/root:' . ($parts ? '/' . implode('/', $parts) : '');
};
$msItem = fn ($id) => ['id' => $id, 'name' => $ms[$id][0], 'size' => 1000] + ($ms[$id][2] === 'folder' ? ['folder' => new stdClass()] : ['file' => new stdClass()])
    + ['parentReference' => ['driveId' => 'd1', 'path' => $msPath($id)]];
$gMime = ['folder' => 'application/vnd.google-apps.folder', 'pdf' => 'application/pdf', 'gdoc' => 'application/vnd.google-apps.document', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
$gItem = fn ($id) => ['id' => $id, 'name' => $g[$id][0], 'mimeType' => $gMime[$g[$id][2]], 'parents' => $g[$id][1] ? [$g[$id][1]] : []];

if (str_ends_with($path, '/oauth2/v2.0/token') || $path === '/google-token') {
    $json(['access_token' => 'stub-token', 'expires_in' => 3600]);
}
if (str_starts_with($path, '/v1.0/shares/')) { $json($msItem('ROOT01')); }
if (preg_match('#^/v1.0/drives/d1/items/([^/]+)/children$#', $path, $m)) {
    $json(['value' => array_map($msItem, array_keys(array_filter($ms, fn ($i) => $i[1] === $m[1])))]);
}
if (preg_match('#^/v1.0/drives/d1/items/([^/]+)/content$#', $path, $m) && isset($ms[$m[1]])) {
    header('Content-Type: application/pdf'); echo $pdf($ms[$m[1]][0]); exit;
}
if (preg_match('#^/v1.0/drives/d1/items/([^/]+)$#', $path, $m) && isset($ms[$m[1]])) { $json($msItem($m[1])); }
if ($path === '/drive/v3/files') {
    preg_match("/'([^']+)' in parents/", $query['q'] ?? '', $m);
    $json(['files' => array_map($gItem, array_keys(array_filter($g, fn ($i) => $i[1] === ($m[1] ?? ''))))]);
}
if (preg_match('#^/drive/v3/files/([^/]+)(/export)?$#', $path, $m) && isset($g[$m[1]])) {
    if (isset($query['alt']) || !empty($m[2])) { header('Content-Type: application/pdf'); echo $pdf($g[$m[1]][0]); exit; }
    $json($gItem($m[1]));
}
$json(['error' => 'stub: not found ' . $path], 404);
