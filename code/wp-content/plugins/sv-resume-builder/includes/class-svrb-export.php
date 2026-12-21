<?php
/**
 * ATS-safe exports: single-column PDF (embedded Unicode DejaVu Sans with
 * ToUnicode so accented names render AND extract exactly) and DOCX.
 * Preview, PDF, DOCX and plain text share one line model so what the
 * student sees is what downloads.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Minimal TTF reader: cmap (format 4/12) + hmtx widths. */
final class SVRB_TTF {
    public string $data;
    public int $unitsPerEm = 1000;
    /** @var array<int,int> unicode codepoint => glyph id */
    public array $cmap = [];
    /** @var array<int,int> glyph id => advance width (font units) */
    public array $widths = [];
    public int $numGlyphs = 0;

    public function __construct(string $path) {
        $this->data = (string) file_get_contents($path);
        $this->parse();
    }

    private function u16(int $off): int {
        return unpack('n', substr($this->data, $off, 2))[1];
    }
    private function s16(int $off): int {
        $v = $this->u16($off);
        return $v >= 0x8000 ? $v - 0x10000 : $v;
    }
    private function u32(int $off): int {
        return unpack('N', substr($this->data, $off, 4))[1];
    }

    private function parse(): void {
        $numTables = $this->u16(4);
        $tables = [];
        for ($i = 0; $i < $numTables; $i++) {
            $off = 12 + $i * 16;
            $tag = substr($this->data, $off, 4);
            $tables[$tag] = ['offset' => $this->u32($off + 8), 'length' => $this->u32($off + 12)];
        }
        if (isset($tables['head'])) {
            $this->unitsPerEm = $this->u16($tables['head']['offset'] + 18);
        }
        if (isset($tables['maxp'])) {
            $this->numGlyphs = $this->u16($tables['maxp']['offset'] + 4);
        }
        $numH = 0;
        if (isset($tables['hhea'])) {
            $numH = $this->u16($tables['hhea']['offset'] + 34);
        }
        if (isset($tables['hmtx'])) {
            $base = $tables['hmtx']['offset'];
            $last = 0;
            for ($g = 0; $g < $this->numGlyphs; $g++) {
                if ($g < $numH) {
                    $last = $this->u16($base + $g * 4);
                }
                $this->widths[$g] = $last;
            }
        }
        if (!isset($tables['cmap'])) {
            return;
        }
        $cmapOff = $tables['cmap']['offset'];
        $numSub = $this->u16($cmapOff + 2);
        $best = null;
        $bestScore = -1;
        for ($i = 0; $i < $numSub; $i++) {
            $rec = $cmapOff + 4 + $i * 8;
            $platform = $this->u16($rec);
            $encoding = $this->u16($rec + 2);
            $subOff = $cmapOff + $this->u32($rec + 4);
            $format = $this->u16($subOff);
            $score = 0;
            if ($format === 12) {
                $score += 10;
            } elseif ($format === 4) {
                $score += 5;
            } else {
                continue;
            }
            if ($platform === 3 && $encoding === 10) {
                $score += 4;
            } elseif ($platform === 3 && $encoding === 1) {
                $score += 3;
            } elseif ($platform === 0) {
                $score += 2;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = [$subOff, $format];
            }
        }
        if ($best === null) {
            return;
        }
        [$subOff, $format] = $best;
        if ($format === 12) {
            $nGroups = $this->u32($subOff + 12);
            for ($g = 0; $g < $nGroups; $g++) {
                $go = $subOff + 16 + $g * 12;
                $start = $this->u32($go);
                $end = $this->u32($go + 4);
                $gid = $this->u32($go + 8);
                for ($cp = $start; $cp <= $end; $cp++) {
                    $this->cmap[$cp] = $gid + ($cp - $start);
                }
            }
        } elseif ($format === 4) {
            $segCount = intdiv($this->u16($subOff + 6), 2);
            $endOff = $subOff + 14;
            $startOff = $endOff + 2 * $segCount + 2;
            $deltaOff = $startOff + 2 * $segCount;
            $rangeOff = $deltaOff + 2 * $segCount;
            for ($s = 0; $s < $segCount; $s++) {
                $end = $this->u16($endOff + $s * 2);
                $start = $this->u16($startOff + $s * 2);
                $delta = $this->s16($deltaOff + $s * 2);
                $ro = $this->u16($rangeOff + $s * 2);
                for ($cp = $start; $cp <= $end && $cp !== 0xFFFF; $cp++) {
                    if ($ro === 0) {
                        $gid = ($cp + $delta) & 0xFFFF;
                    } else {
                        $gOff = $rangeOff + $s * 2 + $ro + 2 * ($cp - $start);
                        $gid = $this->u16($gOff);
                        if ($gid !== 0) {
                            $gid = ($gid + $delta) & 0xFFFF;
                        }
                    }
                    if ($gid !== 0) {
                        $this->cmap[$cp] = $gid;
                    }
                }
            }
        }
    }

    public function glyph(int $cp): int {
        return $this->cmap[$cp] ?? 0;
    }

    public function width1000(int $gid): int {
        $w = $this->widths[$gid] ?? $this->unitsPerEm;
        return (int) round($w * 1000 / max(1, $this->unitsPerEm));
    }
}

final class SVRB_Export {

    private static function font_path(bool $bold): string {
        $candidates = $bold
            ? ['/usr/share/fonts/dejavu-sans-fonts/DejaVuSans-Bold.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf']
            : ['/usr/share/fonts/dejavu-sans-fonts/DejaVuSans.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'];
        foreach ($candidates as $c) {
            if (is_readable($c)) {
                return $c;
            }
        }
        return '';
    }

    /** Shared line model: list of [text, style] where style in name,headline,contact,heading,body,bullet,meta. */
    public static function lines(array $resume): array {
        $lines = [];
        $add = static function (string $text, string $style) use (&$lines): void {
            if (trim($text) !== '') {
                $lines[] = [$text, $style];
            }
        };
        $add((string) ($resume['name'] ?? ''), 'name');
        $add((string) ($resume['headline'] ?? ''), 'headline');
        $contact = array_filter([
            (string) ($resume['location'] ?? ''),
            (string) ($resume['email'] ?? ''),
            (string) ($resume['phone'] ?? ''),
            implode('  ·  ', array_map('strval', (array) ($resume['links'] ?? []))),
        ], static fn($p) => trim((string) $p) !== '');
        $add(implode('  |  ', $contact), 'contact');

        if (trim((string) ($resume['summary'] ?? '')) !== '') {
            $add('Professional Summary', 'heading');
            $add((string) $resume['summary'], 'body');
        }
        if (!empty($resume['skills'])) {
            $add('Skills', 'heading');
            $add(implode('  ·  ', array_map('strval', (array) $resume['skills'])), 'body');
        }
        if (!empty($resume['experience'])) {
            $add('Experience', 'heading');
            foreach ((array) $resume['experience'] as $job) {
                $title = trim((string) ($job['role'] ?? ''));
                $company = trim((string) ($job['company'] ?? ''));
                $add($company !== '' ? $title . ' — ' . $company : $title, 'jobtitle');
                $meta = array_filter([(string) ($job['dates'] ?? ''), (string) ($job['location'] ?? '')], static fn($p) => trim((string) $p) !== '');
                $add(implode('  |  ', $meta), 'meta');
                foreach ((array) ($job['bullets'] ?? []) as $b) {
                    $add((string) $b, 'bullet');
                }
            }
        }
        if (!empty($resume['projects'])) {
            $add('Projects', 'heading');
            foreach ((array) $resume['projects'] as $pr) {
                $add((string) ($pr['name'] ?? ''), 'jobtitle');
                $desc = trim((string) ($pr['description'] ?? ''));
                $tools = array_map('strval', (array) ($pr['tools'] ?? []));
                if (!empty($tools)) {
                    $desc .= ($desc !== '' ? ' ' : '') . '(' . implode(', ', $tools) . ')';
                }
                $add($desc, 'body');
            }
        }
        if (!empty($resume['education'])) {
            $add('Education', 'heading');
            foreach ((array) $resume['education'] as $ed) {
                $line = trim((string) ($ed['credential'] ?? ''));
                $school = trim((string) ($ed['school'] ?? ''));
                $add($school !== '' ? $line . ' — ' . $school : $line, 'jobtitle');
                $meta = array_filter([(string) ($ed['dates'] ?? ''), (string) ($ed['details'] ?? '')], static fn($p) => trim((string) $p) !== '');
                $add(implode('  |  ', $meta), 'meta');
            }
        }
        if (!empty($resume['certifications'])) {
            $add('Certifications', 'heading');
            foreach ((array) $resume['certifications'] as $cert) {
                $add((string) $cert, 'bullet');
            }
        }
        if (!empty($resume['languages'])) {
            $add('Languages', 'heading');
            $add(implode('  ·  ', array_map('strval', (array) $resume['languages'])), 'body');
        }
        return $lines;
    }

    public static function plain_text(array $resume): string {
        $out = [];
        foreach (self::lines($resume) as [$text, $style]) {
            if ($style === 'heading') {
                $out[] = '';
                $out[] = strtoupper($text);
            } elseif ($style === 'bullet') {
                $out[] = '• ' . $text;
            } else {
                $out[] = $text;
            }
        }
        return trim(implode("\n", $out)) . "\n";
    }

    public static function filename(array $resume, string $ext): string {
        $name = (string) ($resume['name'] ?? 'resume');
        if (class_exists('Normalizer')) {
            $n = Normalizer::normalize($name, Normalizer::FORM_C);
            if ($n !== false) {
                $name = $n;
            }
        }
        $base = preg_replace('/[^\p{L}\p{N}]+/u', '-', $name);
        $base = trim((string) $base, '-');
        if ($base === '') {
            $base = 'resume';
        }
        return $base . '-resume.' . $ext;
    }

    // ------------------------------------------------------------------ PDF

    private static function utf8_codepoints(string $s): array {
        $out = [];
        $len = strlen($s);
        for ($i = 0; $i < $len;) {
            $b = ord($s[$i]);
            if ($b < 0x80) {
                $out[] = $b;
                $i += 1;
            } elseif ($b >= 0xF0) {
                $out[] = (($b & 0x07) << 18) | ((ord($s[$i + 1]) & 0x3F) << 12) | ((ord($s[$i + 2]) & 0x3F) << 6) | (ord($s[$i + 3]) & 0x3F);
                $i += 4;
            } elseif ($b >= 0xE0) {
                $out[] = (($b & 0x0F) << 12) | ((ord($s[$i + 1]) & 0x3F) << 6) | (ord($s[$i + 2]) & 0x3F);
                $i += 3;
            } elseif ($b >= 0xC0) {
                $out[] = (($b & 0x1F) << 6) | (ord($s[$i + 1]) & 0x3F);
                $i += 2;
            } else {
                $i += 1;
            }
        }
        return $out;
    }

    private static function text_width(string $text, SVRB_TTF $font, float $size): float {
        $w = 0;
        foreach (self::utf8_codepoints($text) as $cp) {
            $w += $font->width1000($font->glyph($cp));
        }
        return $w * $size / 1000;
    }

    /** Wrap text to max width; returns lines. */
    private static function wrap(string $text, SVRB_TTF $font, float $size, float $maxW): array {
        $words = preg_split('/\s+/u', trim($text));
        $lines = [];
        $cur = '';
        foreach ((array) $words as $word) {
            $trial = $cur === '' ? $word : $cur . ' ' . $word;
            if (self::text_width($trial, $font, $size) <= $maxW || $cur === '') {
                $cur = $trial;
            } else {
                $lines[] = $cur;
                $cur = $word;
            }
        }
        if ($cur !== '') {
            $lines[] = $cur;
        }
        return $lines ?: [''];
    }

    private static function encode_text(string $text, SVRB_TTF $font, array &$usedGlyphs): string {
        $hex = '';
        foreach (self::utf8_codepoints($text) as $cp) {
            $gid = $font->glyph($cp);
            if ($gid === 0 && $cp > 127) {
                // Fallback: base letter glyph, extraction stays exact via ToUnicode.
                $base = self::base_letter($cp);
                $gid = $font->glyph($base);
            }
            $usedGlyphs[$gid] = $cp;
            $hex .= sprintf('%04X', $gid);
        }
        return $hex;
    }

    private static function base_letter(int $cp): int {
        $ch = mb_chr($cp, 'UTF-8');
        if ($ch === false) {
            return 63;
        }
        $conv = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $ch);
        if ($conv !== false && $conv !== '') {
            return ord($conv[0]);
        }
        return 63;
    }

    private static function tounicode_cmap(array $usedGlyphs): string {
        $entries = [];
        foreach ($usedGlyphs as $gid => $cp) {
            if ($cp <= 0xFFFF) {
                $entries[] = sprintf('<%04X> <%04X>', $gid, $cp);
            } else {
                $v = $cp - 0x10000;
                $entries[] = sprintf('<%04X> <%04X%04X>', $gid, 0xD800 + ($v >> 10), 0xDC00 + ($v & 0x3FF));
            }
        }
        $out = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
        foreach (array_chunk($entries, 100) as $chunk) {
            $out .= count($chunk) . " beginbfchar\n" . implode("\n", $chunk) . "\nendbfchar\n";
        }
        $out .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
        return $out;
    }

    public static function pdf(array $resume): string {
        $regularPath = self::font_path(false);
        $boldPath = self::font_path(true);
        if ($regularPath === '') {
            return '';
        }
        $regular = new SVRB_TTF($regularPath);
        $bold = $boldPath !== '' ? new SVRB_TTF($boldPath) : $regular;

        $pageW = 612.0;
        $pageH = 792.0;
        $margin = 54.0;
        $contentW = $pageW - 2 * $margin;

        $styles = [
            'name' => ['font' => 'B', 'size' => 20.0, 'leading' => 24.0, 'before' => 0.0, 'after' => 2.0, 'color' => '0.04 0.12 0.27'],
            'headline' => ['font' => 'R', 'size' => 11.5, 'leading' => 14.0, 'before' => 0.0, 'after' => 2.0, 'color' => '0.16 0.23 0.40'],
            'contact' => ['font' => 'R', 'size' => 9.5, 'leading' => 12.0, 'before' => 0.0, 'after' => 8.0, 'color' => '0.29 0.35 0.47'],
            'heading' => ['font' => 'B', 'size' => 12.0, 'leading' => 15.0, 'before' => 12.0, 'after' => 4.0, 'color' => '0.04 0.12 0.27', 'upper' => true, 'rule' => true],
            'jobtitle' => ['font' => 'B', 'size' => 10.5, 'leading' => 13.5, 'before' => 6.0, 'after' => 0.0, 'color' => '0.08 0.13 0.23'],
            'meta' => ['font' => 'R', 'size' => 9.5, 'leading' => 12.0, 'before' => 0.0, 'after' => 2.0, 'color' => '0.35 0.42 0.55'],
            'body' => ['font' => 'R', 'size' => 10.5, 'leading' => 14.0, 'before' => 0.0, 'after' => 4.0, 'color' => '0.08 0.13 0.23'],
            'bullet' => ['font' => 'R', 'size' => 10.5, 'leading' => 14.0, 'before' => 0.0, 'after' => 2.0, 'color' => '0.08 0.13 0.23', 'indent' => 14.0, 'prefix' => '• '],
        ];

        // Layout pass: pages of ops.
        $pages = [];
        $ops = [];
        $usedR = [];
        $usedB = [];
        $y = $pageH - $margin;
        $newPage = static function () use (&$pages, &$ops, &$y, $pageH, $margin): void {
            if (!empty($ops)) {
                $pages[] = $ops;
            }
            $ops = [];
            $y = $pageH - $margin;
        };
        foreach (self::lines($resume) as [$text, $styleName]) {
            $st = $styles[$styleName] ?? $styles['body'];
            $font = $st['font'] === 'B' ? $bold : $regular;
            $display = !empty($st['upper']) ? mb_strtoupper($text, 'UTF-8') : $text;
            $indent = (float) ($st['indent'] ?? 0);
            $prefix = (string) ($st['prefix'] ?? '');
            $availW = $contentW - $indent;
            $wrapped = self::wrap($prefix . $display, $font, (float) $st['size'], $availW);
            $need = (float) $st['before'] + count($wrapped) * (float) $st['leading'] + (float) $st['after'];
            if ($y - $need < $margin && $y < $pageH - $margin) {
                $newPage();
            }
            $y -= (float) $st['before'];
            if (!empty($st['rule'])) {
                $ruleY = $y + 3;
                $ops[] = sprintf("0.85 0.89 0.94 RG 0.7 w %.2F %.2F m %.2F %.2F l S", $margin, $ruleY, $pageW - $margin, $ruleY);
            }
            foreach ($wrapped as $i => $line) {
                $y -= (float) $st['leading'];
                $x = $margin + ($i === 0 ? $indent : $indent + 10);
                $used = $st['font'] === 'B' ? $usedB : $usedR;
                $hex = self::encode_text($line, $font, $used);
                if ($st['font'] === 'B') {
                    $usedB = $used;
                } else {
                    $usedR = $used;
                }
                $fontRef = $st['font'] === 'B' ? '/FB' : '/FR';
                $ops[] = sprintf("BT %s rg %s %.1F Tf %.2F %.2F Td <%s> Tj ET", $st['color'], $fontRef, (float) $st['size'], $x, $y, $hex);
            }
            $y -= (float) $st['after'];
        }
        $newPage();
        if (empty($pages)) {
            $pages = [[]];
        }

        // Assemble objects.
        $objects = [];
        $addObj = static function (string $body) use (&$objects): int {
            $objects[] = $body;
            return count($objects);
        };
        $fontObj = static function (SVRB_TTF $font, array $used, string $name) use ($addObj): int {
            $widths = [];
            $maxGid = $used ? max(array_keys($used)) : 0;
            for ($g = 0; $g <= $maxGid; $g++) {
                $widths[] = $font->width1000($g);
            }
            $fontFile = $addObj('<< /Length ' . strlen($font->data) . ' /Length1 ' . strlen($font->data) . " >>\nstream\n" . $font->data . "\nendstream");
            $descriptor = $addObj("<< /Type /FontDescriptor /FontName /{$name} /Flags 4 /FontBBox [0 -200 1000 900] /Ascent 900 /Descent -200 /CapHeight 700 /StemV 80 /FontFile2 {$fontFile} 0 R >>");
            $cidFont = $addObj("<< /Type /Font /Subtype /CIDFontType2 /BaseFont /{$name} /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor {$descriptor} 0 R /DW 1000 /W [0 [" . implode(' ', $widths) . ']] >>');
            $cmap = self::tounicode_cmap($used);
            $toUni = $addObj('<< /Length ' . strlen($cmap) . " >>\nstream\n" . $cmap . 'endstream');
            return $addObj("<< /Type /Font /Subtype /Type0 /BaseFont /{$name} /Encoding /Identity-H /DescendantFonts [{$cidFont} 0 R] /ToUnicode {$toUni} 0 R >>");
        };
        $frObj = $fontObj($regular, $usedR, 'DejaVuSans');
        $fbObj = $fontObj($bold, $usedB, 'DejaVuSans-Bold');

        $pageObjs = [];
        $pagesObjNum = count($objects) + count($pages) * 2 + 1;
        foreach ($pages as $pageOps) {
            $content = implode("\n", $pageOps) . "\n";
            $contentObj = $addObj('<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream');
            $pageObjs[] = $addObj("<< /Type /Page /Parent {$pagesObjNum} 0 R /MediaBox [0 0 612 792] /Resources << /Font << /FR {$frObj} 0 R /FB {$fbObj} 0 R >> >> /Contents {$contentObj} 0 R >>");
        }
        $pagesObj = $addObj('<< /Type /Pages /Kids [' . implode(' ', array_map(static fn($n) => $n . ' 0 R', $pageObjs)) . '] /Count ' . count($pageObjs) . ' >>');
        $catalog = $addObj("<< /Type /Catalog /Pages {$pagesObj} 0 R >>");

        $pdf = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[$i + 1] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xrefPos = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root {$catalog} 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";
        return $pdf;
    }

    // ----------------------------------------------------------------- DOCX

    private static function xesc(string $s): string {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    public static function docx(array $resume): string {
        $paras = '';
        foreach (self::lines($resume) as [$text, $style]) {
            $size = 21; // half-points
            $bold = false;
            $color = '14203A';
            $before = 0;
            $after = 60;
            $indent = 0;
            $display = $text;
            switch ($style) {
                case 'name':
                    $size = 36;
                    $bold = true;
                    $color = '0A1F44';
                    $after = 40;
                    break;
                case 'headline':
                    $size = 23;
                    $color = '293B66';
                    break;
                case 'contact':
                    $size = 19;
                    $color = '4A5A75';
                    $after = 160;
                    break;
                case 'heading':
                    $size = 24;
                    $bold = true;
                    $color = '0A1F44';
                    $before = 240;
                    $after = 80;
                    $display = mb_strtoupper($text, 'UTF-8');
                    break;
                case 'jobtitle':
                    $bold = true;
                    $before = 120;
                    $after = 0;
                    break;
                case 'meta':
                    $size = 19;
                    $color = '596B8C';
                    $after = 40;
                    break;
                case 'bullet':
                    $display = '• ' . $text;
                    $indent = 280;
                    $after = 40;
                    break;
            }
            $paras .= '<w:p><w:pPr>'
                . ($before ? '<w:spacing w:before="' . $before . '" w:after="' . $after . '"/>' : '<w:spacing w:after="' . $after . '"/>')
                . ($indent ? '<w:ind w:left="' . $indent . '" w:hanging="180"/>' : '')
                . '</w:pPr><w:r><w:rPr>'
                . '<w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/>'
                . ($bold ? '<w:b/>' : '')
                . '<w:color w:val="' . $color . '"/><w:sz w:val="' . $size . '"/><w:szCs w:val="' . $size . '"/>'
                . '</w:rPr><w:t xml:space="preserve">' . self::xesc($display) . '</w:t></w:r></w:p>';
        }
        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            . $paras
            . '<w:sectPr><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:top="1080" w:right="1080" w:bottom="1080" w:left="1080"/></w:sectPr>'
            . '</w:body></w:document>';
        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>';
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';

        $tmp = tempnam(sys_get_temp_dir(), 'svrb_docx_');
        if ($tmp === false) {
            return '';
        }
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            return '';
        }
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rels);
        $zip->addFromString('word/document.xml', $document);
        $zip->close();
        $data = (string) file_get_contents($tmp);
        @unlink($tmp);
        return $data;
    }
}
