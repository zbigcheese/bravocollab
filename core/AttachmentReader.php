<?php
/**
 * AttachmentReader — turns an uploaded file into something an AI assistant can
 * read over MCP: pictures as (scaled-down) images, text and Office files as
 * plain text, PDFs as the file itself. Everything else gets a short note.
 */
class AttachmentReader
{
    /** Longest side of a picture; larger ones are scaled down by the assistant anyway. */
    private const MAX_SIDE = 1568;
    private const MAX_ORIGINAL_IMAGE = 1024 * 1024;
    private const MAX_PDF = 3 * 1024 * 1024;
    private const MAX_TEXT_FILE = 5 * 1024 * 1024;
    /** Unpacked size of one part of an Office file. */
    private const MAX_PART = 30 * 1024 * 1024;
    private const MAX_CHARS = 500000;

    /** @return array{text?: string, block?: array, note?: string} */
    public static function read(string $path, string $mime, ?string $thumbPath = null): array
    {
        if (!is_file($path)) return ['note' => 'The file is missing on the server.'];

        if (in_array($mime, IMAGE_MIME_TYPES, true)) return self::image($path, $thumbPath);
        if ($mime === 'application/pdf') return self::pdf($path);
        if (str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'image/svg+xml'], true)) {
            $text = (string) file_get_contents($path, false, null, 0, self::MAX_TEXT_FILE);
            if (!mb_check_encoding($text, 'UTF-8')) {
                $text = (string) @iconv('Windows-1250', 'UTF-8//IGNORE', $text);
            }
            return ['text' => mb_substr($text, 0, self::MAX_CHARS)];
        }
        // Office files are zip archives, and finfo sometimes reports them as such.
        if (str_contains($mime, 'openxmlformats') || $mime === 'application/zip') return self::archive($path);

        return ['note' => 'The content of this file type cannot be read here; open the link in a browser.'];
    }

    // ---- Pictures ----

    private static function image(string $path, ?string $thumbPath): array
    {
        $info = @getimagesize($path);
        if (!$info) return ['note' => 'The picture could not be opened.'];
        [$w, $h] = $info;

        if (max($w, $h) <= self::MAX_SIDE && filesize($path) <= self::MAX_ORIGINAL_IMAGE) {
            return ['block' => self::imageBlock((string) file_get_contents($path), $info['mime'])];
        }
        if (!self::hasMemoryFor($w, $h) || !($img = @imagecreatefromstring((string) file_get_contents($path)))) {
            return $thumbPath !== null && is_file($thumbPath)
                ? ['block' => self::imageBlock((string) file_get_contents($thumbPath), 'image/jpeg'), 'note' => 'Only a small preview is available for this picture.']
                : ['note' => 'The picture is too large to show here.'];
        }

        $scale = min(1, self::MAX_SIDE / max($w, $h));
        $newW = max(1, (int) round($w * $scale));
        $newH = max(1, (int) round($h * $scale));
        $out = imagecreatetruecolor($newW, $newH);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // JPEG has no transparency
        imagecopyresampled($out, $img, 0, 0, 0, 0, $newW, $newH, $w, $h);
        imagedestroy($img);

        // Phones store the rotation next to the pixels; it is lost on re-encoding.
        $exif = $info['mime'] === 'image/jpeg' && function_exists('exif_read_data') ? @exif_read_data($path) : false;
        $angle = [3 => 180, 6 => -90, 8 => 90][(int) ($exif['Orientation'] ?? 0)] ?? 0;
        if ($angle) $out = imagerotate($out, $angle, 0);

        ob_start();
        imagejpeg($out, null, 82);
        $bytes = (string) ob_get_clean();
        imagedestroy($out);
        return ['block' => self::imageBlock($bytes, 'image/jpeg')];
    }

    private static function imageBlock(string $bytes, string $mime): array
    {
        return ['type' => 'image', 'data' => base64_encode($bytes), 'mimeType' => $mime];
    }

    /** Running out of memory can't be caught, so check before decoding. */
    private static function hasMemoryFor(int $w, int $h): bool
    {
        $needed = $w * $h * 5 + 64 * 1024 * 1024;
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit > 0 && $limit < memory_get_usage() + $needed && $needed <= 384 * 1024 * 1024) {
            @ini_set('memory_limit', (string) (memory_get_usage() + $needed));
            $limit = self::bytes((string) ini_get('memory_limit'));
        }
        return $limit <= 0 || $limit >= memory_get_usage() + $needed;
    }

    private static function bytes(string $v): int
    {
        return (int) $v * (['k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3][strtolower(substr($v, -1))] ?? 1);
    }

    // ---- Documents ----

    private static function pdf(string $path): array
    {
        if (filesize($path) > self::MAX_PDF) return ['note' => 'This PDF is too large to pass on; open the link in a browser.'];
        return [
            'block' => ['type' => 'resource', 'resource' => [
                'uri' => 'bravocollab://attachment/' . basename($path),
                'mimeType' => 'application/pdf',
                'blob' => base64_encode((string) file_get_contents($path)),
            ]],
            'note' => 'The PDF is attached to this result. If you cannot open it, say so and give the user the link.',
        ];
    }

    private static function archive(string $path): array
    {
        $zip = class_exists('ZipArchive') ? new ZipArchive() : null;
        if (!$zip || $zip->open($path) !== true) return ['note' => 'The file could not be opened.'];
        try {
            if ($zip->locateName('word/document.xml') !== false) {
                $text = self::plain(self::part($zip, 'word/document.xml'), 'w');
            } elseif ($zip->locateName('xl/workbook.xml') !== false) {
                $text = self::workbook($zip);
            } elseif ($zip->locateName('ppt/presentation.xml') !== false) {
                $text = '';
                foreach (self::parts($zip, '~^ppt/slides/slide\d+\.xml$~') as $i => $name) {
                    $text .= '--- Slide ' . ($i + 1) . " ---\n" . self::plain(self::part($zip, $name), 'a') . "\n\n";
                }
            } else {
                $names = [];
                for ($i = 0; $i < min($zip->numFiles, 500); $i++) $names[] = $zip->getNameIndex($i);
                return ['text' => implode("\n", $names), 'note' => 'An archive; these are the names of the files in it.'];
            }
        } finally {
            $zip->close();
        }
        return ['text' => mb_substr(trim($text), 0, self::MAX_CHARS)];
    }

    /** @return string[] matching parts in natural order (slide2 before slide10) */
    private static function parts(ZipArchive $zip, string $pattern): array
    {
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match($pattern, $name)) $out[] = $name;
        }
        natsort($out);
        return array_values($out);
    }

    private static function part(ZipArchive $zip, string $name): string
    {
        $stat = $zip->statName($name);
        if (!$stat || $stat['size'] > self::MAX_PART) return '';
        return (string) $zip->getFromName($name, self::MAX_PART);
    }

    /** Text of WordprocessingML ($ns = w) or DrawingML ($ns = a). */
    private static function plain(string $xml, string $ns): string
    {
        $xml = preg_replace("~<{$ns}:(delText|instrText)\b[^>]*>.*?</{$ns}:\\1>~s", '', $xml);
        $xml = preg_replace(["~<{$ns}:tab/>|</{$ns}:tc>~", "~<{$ns}:br\b[^>]*/>|</{$ns}:p>~"], ["\t", "\n"], (string) $xml);
        $text = html_entity_decode(strip_tags((string) $xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    private static function workbook(ZipArchive $zip): string
    {
        $load = static fn(string $name) => @simplexml_load_string(self::part($zip, $name), 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT);

        $strings = [];
        foreach (($load('xl/sharedStrings.xml') ?: null)?->si ?? [] as $si) {
            $strings[] = html_entity_decode(strip_tags($si->asXML()), ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        $files = [];
        foreach (($load('xl/_rels/workbook.xml.rels') ?: null)?->Relationship ?? [] as $rel) {
            $target = (string) $rel['Target'];
            $files[(string) $rel['Id']] = $target[0] === '/' ? substr($target, 1) : 'xl/' . $target;
        }

        $text = '';
        $relNs = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        foreach (($load('xl/workbook.xml') ?: null)?->sheets->sheet ?? [] as $sheet) {
            $text .= '--- Sheet: ' . $sheet['name'] . " ---\n";
            $data = $load($files[(string) $sheet->attributes($relNs)['id']] ?? '');
            foreach (($data ?: null)?->sheetData->row ?? [] as $row) {
                $cells = [];
                foreach ($row->c as $c) {
                    $value = match ((string) $c['t']) {
                        's'         => $strings[(int) $c->v] ?? '',
                        'inlineStr' => html_entity_decode(strip_tags($c->is->asXML()), ENT_QUOTES | ENT_XML1, 'UTF-8'),
                        default     => (string) $c->v,
                    };
                    $cells[self::column((string) $c['r'], count($cells))] = str_replace(["\t", "\r", "\n"], ' ', $value);
                }
                if (!$cells) continue;
                $line = [];
                for ($i = 0, $last = min(max(array_keys($cells)), 199); $i <= $last; $i++) $line[] = $cells[$i] ?? '';
                $text .= rtrim(implode("\t", $line)) . "\n";
                if (strlen($text) > self::MAX_CHARS * 2) break 2;
            }
            $text .= "\n";
        }
        return $text;
    }

    /** "C7" => 2 */
    private static function column(string $ref, int $fallback): int
    {
        if (!preg_match('/^[A-Z]{1,3}/', $ref, $m)) return $fallback;
        $n = 0;
        foreach (str_split($m[0]) as $ch) $n = $n * 26 + ord($ch) - 64;
        return $n - 1;
    }
}
