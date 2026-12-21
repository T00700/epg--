<?php
/**
 * EPG M3U 替换 / 生成工具
 * 兼容 PHP 7.1+
 *
 * 功能：
 *   1. 上传 M3U → 替换 / 补全 tvg-id 和 tvg-name（含多源候选匹配）
 *   2. 上传 TXT → 解析频道列表生成 M3U
 *   3. 简体输出 → 简体目录匹配 + url-tvg → swepg.xml.gz
 *   4. 繁体输出 → 繁体目录匹配 + url-tvg → twepg.xml.gz
 *   5. 已有 tvg-id / tvg-name 也重新校验替换（不限于空值）
 */

// ============ 配置 ============
$similarityThreshold = 75;

$epgUrls = [
    'traditional' => 'https://github.com/zzq1234567890/epg/raw/refs/heads/main/twepg.xml.gz',
    'simplified'  => 'https://github.com/zzq1234567890/epg/raw/refs/heads/main/swepg.xml.gz',
];

$directoryUrls = [
    'simplified'  => 'https://raw.githubusercontent.com/zzq1234567890/epg/refs/heads/main/%E7%AE%80%E4%BD%93%E7%94%B5%E8%A7%86%E5%8F%B0%E7%9B%AE%E5%BD%95.txt',
    'traditional' => 'https://raw.githubusercontent.com/zzq1234567890/epg/refs/heads/main/%E7%B9%81%E9%AB%94%E9%9B%BB%E8%A6%96%E5%8F%B0%E7%9B%AE%E9%8C%84.txt',
];
$directoryUrls['original'] = $directoryUrls['traditional'];

// ============ 简繁转换 ============
$TW_REPLACE_FROM = ['臺', '採', '裏', '着', '檯', '訊息'];
$TW_REPLACE_TO   = ['台', '采', '裡', '著', '台', '消息'];

$openccCacheDir = sys_get_temp_dir() . '/opencc_maps';
$stMap = null;
$tsMap = null;

function loadOpenCCMap(string $url, string $cacheFile): array {
    $content = false;
    if (is_readable($cacheFile) && (time() - filemtime($cacheFile) < 86400)) {
        $content = @file_get_contents($cacheFile);
    }
    if ($content === false) {
        $ctx = stream_context_create(['http' => ['timeout' => 15]]);
        $content = @file_get_contents($url, false, $ctx);
        if ($content !== false) @file_put_contents($cacheFile, $content);
        elseif (is_readable($cacheFile)) $content = file_get_contents($cacheFile);
    }
    if ($content === false) return [];
    $map = [];
    foreach (explode("\n", $content) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        $parts = preg_split('/\t+/', $line, 2);
        if (count($parts) < 2) continue;
        $key = trim($parts[0]);
        $targets = preg_split('/\s+/', trim($parts[1]));
        if (!empty($targets)) {
            $target = $targets[0];
            if ($key !== $target && $key !== '') $map[$key] = $target;
        }
    }
    return $map;
}

function getSTMap(): array {
    global $stMap, $openccCacheDir;
    if ($stMap === null) {
        if (!is_dir($openccCacheDir)) @mkdir($openccCacheDir, 0755, true);
        $stMap = loadOpenCCMap(
            'https://raw.githubusercontent.com/BYVoid/OpenCC/master/data/dictionary/STCharacters.txt',
            $openccCacheDir . '/STCharacters.txt'
        );
    }
    return $stMap;
}

function getTSMap(): array {
    global $tsMap, $openccCacheDir;
    if ($tsMap === null) {
        if (!is_dir($openccCacheDir)) @mkdir($openccCacheDir, 0755, true);
        $tsMap = loadOpenCCMap(
            'https://raw.githubusercontent.com/BYVoid/OpenCC/master/data/dictionary/TSCharacters.txt',
            $openccCacheDir . '/TSCharacters.txt'
        );
    }
    return $tsMap;
}

function convertToSimplified(string $text): string {
    if ($text === '') return '';
    if (class_exists('Transliterator')) {
        $t = @Transliterator::create('Traditional-Simplified');
        if ($t) return $t->transliterate($text);
    }
    $map = getTSMap();
    return empty($map) ? $text : strtr($text, $map);
}

function convertToTraditional(string $text): string {
    global $TW_REPLACE_FROM, $TW_REPLACE_TO;
    if ($text === '') return '';
    // 1. 先统一为简体（消除输入歧义）
    $text = convertToSimplified($text);
    // 2. 简转繁
    $usedIntl = false;
    if (class_exists('Transliterator')) {
        $t = @Transliterator::create('Simplified-Traditional');
        if ($t) { $text = $t->transliterate($text); $usedIntl = true; }
    }
    if (!$usedIntl) {
        $map = getSTMap();
        if (!empty($map)) $text = strtr($text, $map);
    }
    // 3. 台湾正体化特殊替换
    return str_replace($TW_REPLACE_FROM, $TW_REPLACE_TO, $text);
}

// ============ 名称匹配 ============

function normalizeName(string $name): string {
    $name = preg_replace('/\s+/u', '', $name);
    $name = mb_strtolower($name, 'UTF-8');
    return convertToSimplified($name); // 跨简繁归一化，提高匹配率
}

function generateCandidates(string $content): array {
    $candidates = [];
    $lines = preg_split('/\r\n|\r|\n/', $content);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $tokens = preg_split('/\s+/u', $line);
        $n = count($tokens);
        foreach ($tokens as $t) $candidates[] = $t;
        for ($i = 0; $i < $n; $i++) {
            if ($i + 1 < $n) $candidates[] = $tokens[$i] . ' ' . $tokens[$i + 1];
            if ($i + 2 < $n) $candidates[] = $tokens[$i] . ' ' . $tokens[$i + 1] . ' ' . $tokens[$i + 2];
        }
    }
    return array_values(array_unique($candidates));
}

function buildIndexes(array $candidates): array {
    $exact = [];
    $byFirstChar = [];
    foreach ($candidates as $c) {
        $norm = normalizeName($c);
        if ($norm === '' || isset($exact[$norm])) continue;
        $exact[$norm] = $c;
        $fc = mb_substr($norm, 0, 1, 'UTF-8');
        $byFirstChar[$fc][] = ['norm' => $norm, 'original' => $c];
    }
    return ['exact' => $exact, 'byFirstChar' => $byFirstChar];
}

function findBestMatch(string $targetName, array $indexes, int $threshold): array {
    $targetNorm = normalizeName($targetName);
    if ($targetNorm === '') return ['', 0];
    if (isset($indexes['exact'][$targetNorm])) {
        return [$indexes['exact'][$targetNorm], 100];
    }
    $fc = mb_substr($targetNorm, 0, 1, 'UTF-8');
    $pool = isset($indexes['byFirstChar'][$fc]) ? $indexes['byFirstChar'][$fc] : null;
    if ($pool === null) {
        $pool = [];
        foreach ($indexes['exact'] as $norm => $original) {
            $pool[] = ['norm' => $norm, 'original' => $original];
        }
    }
    $targetLen = mb_strlen($targetNorm, 'UTF-8');
    $bestName = '';
    $bestPercent = 0;
    foreach ($pool as $item) {
        $len = mb_strlen($item['norm'], 'UTF-8');
        $maxLen = max($targetLen, $len);
        if ($maxLen > 0 && abs($targetLen - $len) / $maxLen > 0.5) continue;
        similar_text($targetNorm, $item['norm'], $percent);
        if ($percent > $bestPercent) {
            $bestPercent = $percent;
            $bestName = $item['original'];
            if ($percent >= 99) break;
        }
    }
    return $bestPercent >= $threshold ? [$bestName, $bestPercent] : ['', $bestPercent];
}

// ============ M3U 处理 ============

function processM3u(string $m3uContent, array $indexes, int $threshold, string $outputMode): string {
    global $epgUrls;

    $lines = preg_split('/\r\n|\r|\n/', $m3uContent);
    $outputLines = [];
    $total = 0;
    $matched = 0;
    $addedId = 0;
    $addedName = 0;
    $replacedId = 0;
    $replacedName = 0;

    foreach ($lines as $line) {
        if (strpos(ltrim($line), '#EXTINF') === 0) {
            $total++;

            // ★ 收集多个候选名称来源（tvg-name 值、tvg-id 值、显示名）
            $nameCandidates = [];

            if (preg_match('/tvg-name="([^"]*)"/', $line, $m)) {
                $v = trim($m[1]);
                if ($v !== '') $nameCandidates[] = $v;
            }
            if (preg_match('/tvg-id="([^"]*)"/', $line, $m)) {
                $v = trim($m[1]);
                if ($v !== '') $nameCandidates[] = $v;
            }
            $lastComma = strrpos($line, ',');
            if ($lastComma !== false) {
                $displayName = trim(substr($line, $lastComma + 1));
                if ($displayName !== '') $nameCandidates[] = $displayName;
            }
            $nameCandidates = array_values(array_unique($nameCandidates));

            // ★ 多源逐一匹配，取相似度最高（相同则取名称更长）的结果
            $matchedName = '';
            $bestPercent = 0;
            $bestLen = 0;
            foreach ($nameCandidates as $cand) {
                $tmp = findBestMatch($cand, $indexes, $threshold);
                if ($tmp[0] !== '') {
                    $len = mb_strlen($tmp[0], 'UTF-8');
                    if ($tmp[1] > $bestPercent || ($tmp[1] == $bestPercent && $len > $bestLen)) {
                        $matchedName = $tmp[0];
                        $bestPercent = $tmp[1];
                        $bestLen = $len;
                    }
                }
            }
            if ($matchedName !== '') $matched++;
            $safe = $matchedName !== '' ? str_replace('"', '\\"', $matchedName) : '';

            // ---- 处理 tvg-id（已有值也校验替换）----
            if (preg_match('/tvg-id="([^"]*)"/', $line, $m)) {
                $oldVal = trim($m[1]);
                if ($matchedName !== '' && $oldVal !== $matchedName) {
                    $line = preg_replace_callback('/tvg-id="[^"]*"/', function() use ($safe) {
                        return 'tvg-id="' . $safe . '"';
                    }, $line, 1);
                    if ($oldVal === '') $addedId++;
                    else $replacedId++;
                }
            } else {
                // 属性完全缺失 → 插入到 #EXTINF:xxx 之后
                $line = preg_replace_callback('/^(#EXTINF:[^,\s]+)/', function($m) use ($safe) {
                    return $m[1] . ' tvg-id="' . $safe . '"';
                }, $line, 1);
                $addedId++;
            }

            // ---- 处理 tvg-name（已有值也校验替换）----
            if (preg_match('/tvg-name="([^"]*)"/', $line, $m)) {
                $oldVal = trim($m[1]);
                if ($matchedName !== '' && $oldVal !== $matchedName) {
                    $line = preg_replace_callback('/tvg-name="[^"]*"/', function() use ($safe) {
                        return 'tvg-name="' . $safe . '"';
                    }, $line, 1);
                    if ($oldVal === '') $addedName++;
                    else $replacedName++;
                }
            } else {
                // 紧跟 tvg-id 后面插入
                $line = preg_replace_callback('/(tvg-id="[^"]*")/', function($m) use ($safe) {
                    return $m[1] . ' tvg-name="' . $safe . '"';
                }, $line, 1);
                $addedName++;
            }
        }
        $outputLines[] = $line;
    }

    $result = implode("\n", $outputLines);

    // ★ 简繁输出 + 强制 url-tvg
    if ($outputMode === 'traditional' || $outputMode === 'simplified') {
        $newEpgUrl = $epgUrls[$outputMode];

        if (preg_match('/^#EXTM3U/m', $result)) {
            $result = preg_replace_callback('/^(#EXTM3U)(.*)$/m', function($m) use ($newEpgUrl) {
                $line = $m[1] . $m[2];
                if (preg_match('/url-tvg="[^"]*"/', $line)) {
                    return preg_replace('/url-tvg="[^"]*"/', 'url-tvg="' . $newEpgUrl . '"', $line);
                }
                return $m[1] . ' url-tvg="' . $newEpgUrl . '"' . $m[2];
            }, $result, 1);
        } else {
            $result = '#EXTM3U url-tvg="' . $newEpgUrl . "\"\n" . $result;
        }

        $result = ($outputMode === 'traditional')
            ? convertToTraditional($result)
            : convertToSimplified($result);
    }

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "频道总数：{$total}，匹配成功：{$matched}\n"
            . "  补 tvg-id：{$addedId}，替换 tvg-id：{$replacedId}\n"
            . "  补 tvg-name：{$addedName}，替换 tvg-name：{$replacedName}\n"
            . "  模式：{$outputMode}\n");
    }
    return $result;
}

// ============ TXT 解析 ============

function parseTxtToChannels(string $content): array {
    $channels = [];
    $currentGroup = '';
    $lines = preg_split('/\r\n|\r|\n/', $content);
    $urlPattern = 'https?:\/\/\S+|rtmp:\/\/\S+|rtsp:\/\/\S+|\S+\.m3u8?\S*';

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;

        if (preg_match('/^(.+?),\s*#genre#\s*$/i', $line, $m)) {
            $currentGroup = trim($m[1]);
            continue;
        }
        if ($line[0] === '#') continue;

        if (preg_match('/^(.+?),\s*(' . $urlPattern . ')$/i', $line, $m)) {
            $channels[] = ['name' => trim($m[1]), 'url' => trim($m[2]), 'group' => $currentGroup];
            continue;
        }
        if (preg_match('/^(.+?)\s+(' . $urlPattern . ')$/i', $line, $m)) {
            $channels[] = ['name' => trim($m[1]), 'url' => trim($m[2]), 'group' => $currentGroup];
            continue;
        }
        $channels[] = ['name' => $line, 'url' => '', 'group' => $currentGroup];
    }
    return $channels;
}

function generateM3uFromChannels(array $channels, array $indexes, int $threshold, string $outputMode): string {
    global $epgUrls;

    $epgUrl = isset($epgUrls[$outputMode]) ? $epgUrls[$outputMode] : $epgUrls['traditional'];
    $lines = ['#EXTM3U url-tvg="' . $epgUrl . '"'];

    $matchedCount = 0;
    foreach ($channels as $ch) {
        $name = $ch['name'];
        $tmp = findBestMatch($name, $indexes, $threshold);
        $matchedName = $tmp[0];

        $tvgName = ($matchedName !== '') ? $matchedName : $name;
        if ($matchedName !== '') $matchedCount++;
        $displayName = $name;

        if ($outputMode === 'traditional') {
            $tvgName = convertToTraditional($tvgName);
            $displayName = convertToTraditional($displayName);
            $group = convertToTraditional($ch['group']);
        } elseif ($outputMode === 'simplified') {
            $tvgName = convertToSimplified($tvgName);
            $displayName = convertToSimplified($displayName);
            $group = convertToSimplified($ch['group']);
        } else {
            $group = $ch['group'];
        }

        $safeTvg = str_replace('"', '\\"', $tvgName);
        $groupAttr = $group !== '' ? ' group-title="' . str_replace('"', '\\"', $group) . '"' : '';

        $lines[] = '#EXTINF:-1 tvg-id="' . $safeTvg . '" tvg-name="' . $safeTvg . '"' . $groupAttr . ',' . $displayName;
        if ($ch['url'] !== '') {
            $lines[] = $ch['url'];
        } else {
            $lines[] = 'http://0.0.0.0/' . rawurlencode($tvgName) . '.m3u8';
        }
    }

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "TXT 解析频道数：" . count($channels) . "，匹配成功：{$matchedCount}，模式：{$outputMode}\n");
    }
    return implode("\n", $lines);
}

// ============ 入口 ============

@set_time_limit(0);
@ini_set('memory_limit', '512M');

// ---------- CLI ----------
if (PHP_SAPI === 'cli') {
    $outputMode = 'traditional';
    $inputFile = null;
    for ($i = 1; $i < $argc; $i++) {
        if ($argv[$i] === '--simple' || $argv[$i] === '-s') $outputMode = 'simplified';
        elseif ($argv[$i] === '--trad' || $argv[$i] === '-t') $outputMode = 'traditional';
        elseif ($argv[$i] === '--original' || $argv[$i] === '-o') $outputMode = 'original';
        else $inputFile = $argv[$i];
    }
    $dirContent = @file_get_contents($directoryUrls[$outputMode]);
    if ($dirContent === false) die("错误：无法获取远程目录文件。\n");
    $indexes = buildIndexes(generateCandidates($dirContent));

    $content = ($inputFile && is_readable($inputFile)) ? file_get_contents($inputFile) : stream_get_contents(STDIN);
    if (empty($content)) die("未提供内容。\n");

    $ext = $inputFile ? strtolower(pathinfo($inputFile, PATHINFO_EXTENSION)) : 'm3u';
    if ($ext === 'txt') {
        $channels = parseTxtToChannels($content);
        echo generateM3uFromChannels($channels, $indexes, $similarityThreshold, $outputMode);
    } else {
        echo processM3u($content, $indexes, $similarityThreshold, $outputMode);
    }
    exit(0);
}

// ---------- Web：POST 处理 ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['m3u_file'])) {
    $file = $_FILES['m3u_file'];
    if ($file['error'] !== UPLOAD_ERR_OK) die("上传失败，错误码：" . $file['error']);

    $outputMode = isset($_POST['output_mode']) ? $_POST['output_mode'] : 'traditional';
    if (!in_array($outputMode, ['traditional', 'simplified', 'original'], true)) {
        $outputMode = 'traditional';
    }

    $dirContent = @file_get_contents($directoryUrls[$outputMode]);
    if ($dirContent === false) die("错误：无法获取远程目录文件。");
    $indexes = buildIndexes(generateCandidates($dirContent));

    $content = file_get_contents($file['tmp_name']);
    $filename = $file['name'];
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $suffixMap = ['traditional' => '_tw', 'simplified' => '_cn', 'original' => '_orig'];
    $suffix = isset($suffixMap[$outputMode]) ? $suffixMap[$outputMode] : '_tw';

    if ($ext === 'txt') {
        $channels = parseTxtToChannels($content);
        $result = generateM3uFromChannels($channels, $indexes, $similarityThreshold, $outputMode);
        $newFilename = basename($filename, '.txt') . $suffix . '.m3u';
    } else {
        $result = processM3u($content, $indexes, $similarityThreshold, $outputMode);
        $newFilename = basename($filename, '.m3u') . $suffix . '.m3u';
    }

    header('Content-Type: audio/x-mpegurl; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $newFilename . '"');
    echo $result;
    exit;
}

// ---------- Web：GET 显示表单 ----------
?>
<!DOCTYPE html>
<html>
<head><meta charset="utf-8"><title>EPG M3U 替换 / 生成工具</title></head>
<body>
<h2>上传 M3U 或 TXT 文件，替换 / 补全 / 生成 tvg-id 与 tvg-name</h2>
<p>• <b>上传 M3U</b>：替换 / 补全 tvg-id 和 tvg-name（已有值也会校验并替换为目录标准名）<br>
   • <b>上传 TXT</b>：解析频道列表生成 M3U</p>
<p>• 简体输出 → <code>#EXTM3U url-tvg="https://github.com/zzq1234567890/epg/raw/refs/heads/main/swepg.xml.gz"</code><br>
   • 繁体输出 → <code>#EXTM3U url-tvg="https://github.com/zzq1234567890/epg/raw/refs/heads/main/twepg.xml.gz"</code></p>
<form method="post" enctype="multipart/form-data">
    <p>
        <label>输出模式：</label>
        <select name="output_mode">
            <option value="traditional">繁体</option>
            <option value="simplified">简体</option>
            <option value="original">保持原样</option>
        </select>
    </p>
    <p>
        <input type="file" name="m3u_file" accept=".m3u,.m3u8,.txt,text/plain" required>
        <button type="submit">处理并下载</button>
    </p>
</form>
<p style="color:#888">提示：TXT 中没有 URL 时，会生成占位符 <code>http://0.0.0.0/频道名.m3u8</code>。</p>
</body>
</html>