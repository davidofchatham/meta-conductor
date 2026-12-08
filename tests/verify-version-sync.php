<?php
/**
 * The release version is written in three places that must agree, and the
 * changelog must have a section for it.
 *
 * Run: php tests/verify-version-sync.php
 */

$root = dirname(__DIR__);

$find = static function (string $file, string $pattern) use ($root): string {
    return preg_match($pattern, (string) file_get_contents("$root/$file"), $m) ? $m[1] : '(not found)';
};

$header = $find('meta-conductor.php', '/^\s*\*\s*Version:\s*(\S+)/m');
$others = [
    'META_CONDUCTOR_VERSION' => $find('meta-conductor.php', "/define\('META_CONDUCTOR_VERSION',\s*'([^']+)'\)/"),
    'readme.txt Stable tag'  => $find('readme.txt', '/^Stable tag:\s*(\S+)/m'),
];

$fails = [];
foreach ($others as $name => $version) {
    if ($version !== $header) $fails[] = "$name is $version, plugin header is $header";
}
if ($find('CHANGELOG.md', '/^## \[(' . preg_quote($header, '/') . ')\]/m') !== $header) {
    $fails[] = "CHANGELOG.md has no '## [$header]' section";
}

if ($fails) {
    echo 'FAIL ', implode("\nFAIL ", $fails), "\n";
    exit(1);
}
echo "VERSION SYNC OK — $header.\n";
