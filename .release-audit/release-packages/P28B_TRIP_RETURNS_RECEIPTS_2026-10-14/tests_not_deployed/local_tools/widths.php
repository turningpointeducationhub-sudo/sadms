<?php
// LOCAL ONLY: print column widths (A–L) and a hash of every cell value of each sheet.
require '/Users/hiteshkulkarni/Downloads/sfa-oms/.release-audit/work/P28b_trip_returns_receipts/tree/apps/api-php/vendor/autoload.php';
$b = \PhpOffice\PhpSpreadsheet\IOFactory::load($argv[1]);
foreach ($b->getAllSheets() as $s) {
    $vals = []; foreach ($s->getRowIterator() as $r) { foreach ($r->getCellIterator() as $c) { $v = $c->getValue(); if ($v !== null && $v !== '') { $vals[] = $c->getCoordinate() . '=' . $v . '|' . $s->getStyle($c->getCoordinate())->getNumberFormat()->getFormatCode(); } } }
    $w = []; foreach (range('A', 'L') as $col) { $d = $s->getColumnDimension($col); $w[] = $col . ':' . round($d->getWidth(), 1); }
    printf("%-22s values=%d sha=%s  widths %s\n", $s->getTitle(), count($vals), substr(hash('sha256', implode("\n", $vals)), 0, 16), implode(' ', $w));
}
