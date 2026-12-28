<?php

/*
 * Builds the package that goes to the market: the files of a commit without what .gitattributes keeps out, and without
 * comments. Names, lines and order stay as they are, so everybody can read and change the code; our notes stay in the
 * repository. Each file begins with whose work it is instead.
 *
 *   php .gitea/package.php <commit|now> <new folder> [file.zip]     now: what is in the working copy, committed or not
 *
 * The tests run on the folder (tests.yml, release.yml), the ZIP is made of the same files. Same file in all four repositories.
 */

const MARK = "\x01"; // stands where a comment was
const KEPT = '~^/\*!|@license|@preserve|@copyright|^//# source~i'; // the notices of others stay
const INTERNAL = '~^(\.git|\.github|tests/|market/|CLAUDE\.md|ROADMAP\.md|ADMIN-DESIGN\.md|SECURITY-RULES\.md|MARKET-RULES\.md|DEV-NOTES\.md)~';

[, $commit, $folder] = $argv + [1 => '', 2 => ''];
$zip = $argv[3] ?? null;
$root = dirname(__DIR__);
$fail = function (string $why): never {
    fwrite(STDERR, 'package: '.$why.PHP_EOL);
    exit(1);
};
$git = function (string $command) use ($root, $fail): string {
    exec('git -C '.escapeshellarg($root).' '.$command.' 2>&1', $lines, $code);
    $code === 0 || $fail("git $command: ".implode(' ', $lines));

    return trim(implode("\n", $lines));
};

$folder !== '' || $fail('usage: php .gitea/package.php <commit|now> <new folder> [file.zip]');
! file_exists($folder) || count(scandir($folder)) === 2 || $fail("$folder is not empty");
is_dir($folder) || mkdir($folder, 0755, true);

if ($commit === 'now') {
    $new = $git('ls-files --others --exclude-standard');
    $new === '' || fwrite(STDERR, "package: not added yet, so not in it: $new".PHP_EOL);
    $commit = $git('stash create') ?: 'HEAD';
}

exec('git -C '.escapeshellarg($root).' archive --format=tar '.escapeshellarg($commit).' | tar -x -C '.escapeshellarg($folder), result_code: $code);
$code === 0 || $fail("could not export $commit");

$product = json_decode(file_get_contents(is_file("$folder/plugin.json") ? "$folder/plugin.json" : "$folder/theme.json"), true);
$licence = is_file("$folder/LICENSE.md") ? 'LICENSE.md' : 'LICENSE';
is_file("$folder/$licence") || $fail('there is no licence in it');
$time = (int) $git('log -1 --format=%ct '.escapeshellarg($commit));
$notice = "{$product['name']} {$product['version']}, copyright ".gmdate('Y', $time)." {$product['authors'][0]}. Licence: $licence";

/** Takes the marks out: a line that was nothing but comment goes as a whole, and no two empty lines are left. */
function tidy(string $text): string
{
    $line = '(?:[ \t]*'.MARK.'(?:[ \t]*'.MARK.')*[ \t]*\R)';
    $text = preg_replace(['~(\R[ \t]*\R)'.$line.'+[ \t]*\R~', '~^'.$line.'~m', '~[ \t]*'.MARK.'(?=[ \t]*(?:\R|\z))~', '~'.MARK.'[ \t]?~'], ['$1', '', '', ''], $text);

    return $text ?? throw new RuntimeException(preg_last_error_msg());
}

$kept = fn (string $comment): bool => (bool) preg_match(KEPT, $comment);

/** PHP without comments. What runs is compared token by token afterwards. */
$php = function (string $code) use ($kept): string {
    $code = str_contains($code, MARK) ? throw new RuntimeException('has the mark in it') : $code;
    $runs = fn (string $code) => array_map(fn (PhpToken $token) => [$token->id, trim($token->text)], array_values(array_filter(
        PhpToken::tokenize($code), fn (PhpToken $token) => ! $token->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE]))));
    $out = '';

    foreach (PhpToken::tokenize($code) as $token) {
        $out .= $token->is([T_COMMENT, T_DOC_COMMENT]) && ! $kept($token->text) ? MARK : $token->text;
    }

    $out = tidy($out);

    return $runs($code) === $runs($out) ? $out : throw new RuntimeException('would run differently');
};

$blade = function (string $code) use ($php): string {
    $code = tidy(preg_replace('~\{\{--.*?--\}\}~s', MARK, $code));

    return preg_replace_callback('~(?<=^|[\s>])@php(?=\s)(?!\s*\()(.*?)@endphp~s', fn (array $match) => '@php'.substr($php('<?php'.$match[1]), 5).'@endphp', $code);
};

$css = fn (string $code): string => preg_replace('~\n{3,}~', "\n\n", tidy(preg_replace_callback('~"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|/\*.*?\*/~s',
    fn (array $match) => $match[0][0] === '/' && ! $kept($match[0]) ? MARK : $match[0], $code)));

$files = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
    $files[] = substr($file->getPathname(), strlen($folder) + 1);
}

sort($files);
$scripts = [];

foreach ($files as $file) {
    ! preg_match(INTERNAL, $file) || $fail("$file is internal");

    if (str_contains($file, '/vendor/')) {
        continue; // the work of others
    }

    $path = "$folder/$file";
    $code = file_get_contents($path);

    try {
        $code = match (true) {
            str_ends_with($file, '.blade.php') => $blade($code),
            str_ends_with($file, '.php') => preg_replace('~^<\?php\R+~', "<?php\n\n// $notice\n\n", $php($code), 1, $count),
            str_ends_with($file, '.css') => "/*! $notice */\n".$css($code),
            str_ends_with($file, '.js') => "/*! $notice */\n".$code,
            default => $code,
        };
    } catch (RuntimeException $e) {
        $fail("$file {$e->getMessage()}");
    }

    file_put_contents($path, $code);

    if (str_ends_with($file, '.js') || (str_ends_with($file, '.blade.php') && str_contains($code, '<script'))) {
        $scripts[] = $path;
    }
}

if ($scripts !== []) {
    passthru('node --expose-internals --no-warnings '.escapeshellarg(__DIR__.'/package.js').' '.implode(' ', array_map(escapeshellarg(...), $scripts)), $code);
    $code === 0 || $fail('a script could not be cleaned');
}

if ($zip !== null) {
    $archive = new ZipArchive();
    $archive->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true || $fail("could not write $zip");

    foreach ($files as $file) {
        $archive->addFile("$folder/$file", $file);
        $archive->setMtimeName($file, $time);
        $archive->setExternalAttributesName($file, ZipArchive::OPSYS_UNIX, 0100644 << 16);
    }

    $archive->close() || $fail("could not write $zip");
}

echo "$notice: ".count($files).' files'.($zip !== null ? ', '.round(filesize($zip) / 1024).' KB' : '').PHP_EOL;
