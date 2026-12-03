<?php
// The smallest valid multi-page PDF: one Helvetica text block per page.
function make_pdf(string $title, array $pages): string {
    $objs = ['<< /Type /Catalog /Pages 2 0 R >>', '', '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
    $kids = [];
    foreach ($pages as $i => $text) {
        $pageNo = 4 + $i * 2;
        $kids[] = "$pageNo 0 R";
        $lines = '(' . $title . ' - page ' . ($i + 1) . ') Tj';
        foreach ($text as $t) {
            $lines .= "\n0 -22 Td ($t) Tj";
        }
        $stream = "BT /F1 13 Tf 60 760 Td\n$lines\nET";
        $objs[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents " . ($pageNo + 1) . ' 0 R >>';
        $objs[] = '<< /Length ' . strlen($stream) . " >>\nstream\n$stream\nendstream";
    }
    $objs[1] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($pages) . ' >>';
    $out = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objs as $i => $o) {
        $offsets[] = strlen($out);
        $out .= ($i + 1) . " 0 obj\n$o\nendobj\n";
    }
    $xref = strlen($out);
    $out .= 'xref' . "\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $o) {
        $out .= str_pad((string) $o, 10, '0', STR_PAD_LEFT) . " 00000 n \n";
    }
    return $out . 'trailer' . "\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
}
