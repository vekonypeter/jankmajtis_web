<?php
// Router for the local review preview (`php -S <addr> <this file>`): serves the site as
// usual and highlights whatever the uncommitted working tree adds to the requested page,
// so the reviewer sees the new rows / news blocks at a glance. The highlight exists only
// in the preview response — tracked pages are never touched, nothing to remove before deploy.
$root = dirname(__DIR__, 3);
$path = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($path === '/') $path = '/index.php';
$file = $root . $path;
if (!is_file($file) || substr($path, -4) !== '.php') return false;

chdir($root);
ob_start();
include $file;
$html = ob_get_clean();

$rel = escapeshellarg(ltrim($path, '/'));
$diff = (string)shell_exec('git diff -U0 -- ' . $rel);
$visible = function ($line) {
    $text = html_entity_decode(strip_tags($line), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return Normalizer::normalize(trim(preg_replace('/\s+/u', ' ', $text)), Normalizer::FORM_C);
};
// Boilerplate the new content shares with existing blocks ("Kapcsolódó dokumentum(ok):",
// a common external link) must not count as new, or every older block lights up too.
$committed = (string)shell_exec('git show HEAD:' . $rel . ' 2>/dev/null');
$oldTexts = array_flip(array_map($visible, explode("\n", $committed)));
preg_match_all('/^\+(?!\+\+)(.*)$/m', $diff, $added);
$urls = [];
$texts = [];
foreach ($added[1] as $line) {
    if (preg_match_all('/(?:href|src)="([^"]+)"/', $line, $m)) {
        foreach ($m[1] as $u) if (strpos($committed, '"' . $u . '"') === false) $urls[] = $u;
    }
    // Visible text of the added line; short fragments would match unrelated blocks.
    $text = $visible($line);
    if (mb_strlen($text) >= 12 && !isset($oldTexts[$text])) $texts[] = $text;
}
$data = json_encode(['urls' => array_values(array_unique($urls)), 'texts' => array_values(array_unique($texts))],
    JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);

$js = <<<'JS'
(function (d) {
  var norm = function (s) { return s.normalize('NFC').replace(/\s+/g, ' ').trim(); };
  var hit = [];
  var mark = function (el) {
    if (hit.indexOf(el) >= 0) return;
    hit.push(el);
    el.style.background = '#fff27a';
    el.style.outline = '2px solid #e0a800';
  };
  // Added links/images: highlight their table row or news block.
  document.querySelectorAll('a[href], img[src], iframe[src]').forEach(function (el) {
    var u = el.getAttribute('href') || el.getAttribute('src');
    if (d.urls.indexOf(u) >= 0) mark(el.closest('tr') || el.closest('.new') || el);
  });
  // Added text: highlight the news block that contains it.
  var texts = d.texts.map(norm);
  document.querySelectorAll('.new').forEach(function (el) {
    var t = norm(el.textContent);
    if (texts.some(function (x) { return t.indexOf(x) >= 0; })) mark(el);
  });
  var b = document.createElement('div');
  b.textContent = 'ELŐNÉZET – ' + hit.length + ' új elem kiemelve';
  b.style.cssText = 'position:fixed;right:10px;bottom:10px;z-index:99999;background:#e0a800;' +
    'color:#000;padding:6px 10px;font:bold 13px sans-serif;border-radius:4px';
  document.body.appendChild(b);
  if (hit.length) hit[0].scrollIntoView({ block: 'center' });
})
JS;
$script = '<script>' . $js . '(' . $data . ');</script>';
echo str_ireplace('</body>', $script . '</body>', $html, $count);
if (!$count) echo $script;
