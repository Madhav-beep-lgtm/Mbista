<?php
declare(strict_types=1);

/**
 * The look of the printed invoice and proforma. Colours, font and corners
 * follow the look the signed-in person chose (see themes.php); sizes, borders
 * and the A4 page are the same in every look.
 */
const INVOICE_LOOKS = [
    // main, soft background, line, text, muted text, accent, corner, font, font file, body size
    'pine' => ['#17594A', '#EEF4F1', '#CFDAD4', '#1B2A25', '#51615A', '#8A5803', '6px', 'IBM Plex Sans', 'ibm-plex-sans-latin-wght-normal.woff2', '13.5px'],
    'plum' => ['#6B2D67', '#F6EFF6', '#DCCFDE', '#2B2130', '#62576A', '#8A3F83', '10px', 'Figtree', 'figtree-latin-wght-normal.woff2', '13.5px'],
    'graphite' => ['#2A2D31', '#F3F4F5', '#CED2D5', '#1F2225', '#565C62', '#9C4A1C', '2px', 'Public Sans', 'public-sans-latin-wght-normal.woff2', '13.5px'],
    'classic' => ['#16325D', '#EFF5FA', '#CBD7E3', '#1A2635', '#4D5B6A', '#1676A3', '4px', 'Segoe UI', '', '13.5px'],
];

function invoice_design_css(): string
{
    [$main, $soft, $line, $text, $muted, $accent, $corner, $font, $file, $size] = INVOICE_LOOKS[current_theme()] ?? INVOICE_LOOKS['classic'];
    $css = $file === '' ? '' : '@font-face { font-family: "' . $font . '"; src: url("' . asset_url('assets/fonts/' . $file) . '") format("woff2"); font-weight: 100 900; font-display: block; }' . "\n";

    return $css . ':root { --main: ' . $main . '; --soft: ' . $soft . '; --line: ' . $line . '; --text: ' . $text . '; --muted: ' . $muted . '; --accent: ' . $accent . '; --corner: ' . $corner . '; }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: "' . $font . '", "Segoe UI", "Nirmala UI", Arial, sans-serif; font-size: ' . $size . '; line-height: 1.5; color: var(--text); background: #eef0f1; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .sheet { width: 210mm; max-width: 100%; margin: 20px auto; padding: 13mm; background: #fff; border-top: 6px solid var(--main); box-shadow: 0 4px 24px rgba(20, 25, 30, 0.12); }
        .top { display: flex; justify-content: space-between; align-items: flex-start; gap: 24px; }
        .identity { display: flex; gap: 14px; min-width: 0; }
        .logo { flex: none; width: 78px; height: 78px; object-fit: contain; }
        .logo-placeholder { display: grid; place-items: center; border-radius: var(--corner); background: var(--main); color: #fff; font-size: 26px; font-weight: 700; }
        .identity h1 { font-size: 21px; line-height: 1.25; font-weight: 700; color: var(--main); }
        .identity p { color: var(--muted); font-size: 12.5px; }
        .doc { flex: none; max-width: 46%; text-align: right; }
        .doc h2 { font-size: 25px; line-height: 1.15; font-weight: 700; letter-spacing: 0.02em; color: var(--main); }
        .doc .np { color: var(--muted); font-size: 12.5px; }
        .badge { display: inline-block; margin-top: 6px; padding: 3px 10px; border: 1px solid var(--accent); border-radius: var(--corner); color: var(--accent); font-size: 11px; font-weight: 600; }
        .badge.is-valid { border-color: var(--main); color: var(--main); }
        .badge.is-cancelled { border-color: #b3261e; color: #b3261e; }
        .strip { display: flex; margin-top: 18px; border: 1px solid var(--line); border-radius: var(--corner); background: var(--soft); }
        .strip div { flex: 1 1 auto; padding: 9px 14px; }
        .strip div + div { border-left: 1px solid var(--line); }
        .strip span { display: block; color: var(--muted); font-size: 11.5px; }
        .strip b { display: block; font-size: 14px; font-weight: 600; }
        .strip small { display: block; color: var(--muted); font-size: 11.5px; }
        .boxes { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-top: 14px; }
        .box { border: 1px solid var(--line); border-radius: var(--corner); overflow: hidden; }
        .box h3 { padding: 7px 14px; border-bottom: 1px solid var(--line); background: var(--soft); color: var(--main); font-size: 12.5px; font-weight: 600; }
        .box .in { display: flex; justify-content: space-between; gap: 12px; padding: 10px 14px 12px; }
        .box .in > div { min-width: 0; flex: 1; }
        .box .name { font-size: 15px; font-weight: 600; }
        .box dl { display: grid; grid-template-columns: max-content 1fr; gap: 2px 14px; font-size: 13px; }
        .box dl + dl { margin-top: 8px; padding-top: 8px; border-top: 1px solid var(--line); }
        .box dt { color: var(--muted); }
        .box dd { overflow-wrap: anywhere; }
        .box dd.big { font-weight: 700; }
        .qr { flex: none; width: 88px; height: 88px; object-fit: contain; }
        table.items { width: 100%; margin-top: 16px; border-collapse: collapse; border: 1px solid var(--line); }
        table.items th { padding: 8px 10px; background: var(--main); color: #fff; font-size: 12.5px; font-weight: 600; text-align: left; }
        table.items td { padding: 9px 10px; border: 1px solid var(--line); vertical-align: top; }
        table.items td strong { font-weight: 600; }
        table.items .c { text-align: center; }
        table.items .r { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .line-sub { color: var(--muted); font-size: 12.5px; }
        .close { display: grid; grid-template-columns: 1fr 76mm; gap: 14px; align-items: start; margin-top: 14px; }
        .words { padding: 10px 14px; border: 1px solid var(--line); border-radius: var(--corner); }
        .words span { display: block; color: var(--muted); font-size: 11.5px; }
        .words b { font-weight: 600; }
        .ask { margin-top: 10px; padding: 10px 14px; border: 1px solid var(--accent); border-left-width: 5px; border-radius: var(--corner); }
        .ask h3 { color: var(--accent); font-size: 13px; font-weight: 700; }
        table.totals { width: 100%; border-collapse: separate; border-spacing: 0; border: 1px solid var(--line); border-radius: var(--corner); overflow: hidden; }
        table.totals td { padding: 7px 12px; border-bottom: 1px solid var(--line); }
        table.totals td:last-child { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        table.totals small { display: block; color: var(--muted); font-size: 11.5px; line-height: 1.3; }
        table.totals tr:last-child td { border-bottom: 0; }
        table.totals tr.grand td { padding: 10px 12px; border-bottom: 0; background: var(--main); color: #fff; font-size: 16px; font-weight: 700; }
        table.totals tr.grand small { color: #fff; font-weight: 400; }
        table.totals tr.due td { font-weight: 700; color: var(--accent); }
        .notes { margin-top: 14px; font-size: 12.5px; }
        .notes b { color: var(--main); font-weight: 600; }
        .notes div + div { margin-top: 5px; }
        .signs { display: grid; grid-template-columns: 72mm 72mm; grid-template-rows: auto auto; justify-content: space-between; margin-top: 40px; }
        .sign { display: grid; grid-row: span 2; grid-template-rows: subgrid; text-align: center; color: var(--muted); font-size: 12.5px; }
        .sign .line { margin-top: 4px; padding-top: 6px; border-top: 1px solid var(--muted); }
        .sign .line b { display: block; color: var(--text); font-weight: 600; }
        .marks { display: flex; justify-content: center; align-items: flex-end; gap: 14px; }
        .sign-img { max-height: 52px; max-width: 45mm; }
        .stamp-img { max-height: 66px; max-width: 30mm; }
        .foot { margin-top: 22px; padding-top: 10px; border-top: 1px solid var(--line); color: var(--muted); font-size: 11.5px; text-align: center; }
        .below { display: flex; justify-content: center; align-items: center; flex-wrap: wrap; gap: 10px 20px; margin: 0 0 30px; }
        .below a { color: var(--main); font-size: 14px; }
        .below button { min-height: 42px; padding: 0 22px; border: 0; border-radius: var(--corner); background: var(--main); color: #fff; font: 600 14px inherit; font-family: inherit; cursor: pointer; }
        @media screen and (max-width: 720px) {
            .sheet { margin: 0 0 20px; padding: 18px 16px; }
            .top, .strip { flex-direction: column; align-items: stretch; }
            .signs { grid-template-columns: 1fr; grid-template-rows: none; gap: 34px; }
            .doc { max-width: none; text-align: left; }
            .strip div + div { border-left: 0; border-top: 1px solid var(--line); }
            .boxes, .close { grid-template-columns: 1fr; }
            .items-wrap { overflow-x: auto; }
        }
        @page { size: A4; margin: 0; }
        @media print {
            body { background: #fff; }
            .sheet { width: auto; margin: 0; padding: 11mm 13mm; border-top: 0; box-shadow: none; -webkit-box-decoration-break: clone; box-decoration-break: clone; }
            thead { display: table-header-group; }
            tr, .box, .strip, .close, .signs, .notes div { break-inside: avoid; }
            .below { display: none; }
        }';
}

/** "Label  value" rows for the boxes; rows without a value are left out. */
function invoice_design_rows(array $rows, string $big = ''): string
{
    $html = '';
    foreach ($rows as $label => $value) {
        if (trim((string) $value) !== '') {
            $html .= '<dt>' . e($label) . '</dt><dd' . ($label === $big ? ' class="big"' : '') . '>' . nl2br(e(trim((string) $value))) . '</dd>';
        }
    }

    return $html === '' ? '' : '<dl>' . $html . '</dl>';
}

/** PAN and VAT numbers as rows. A box filled with a word instead of a number is not printed. */
function invoice_design_tax_numbers(string $pan, string $vat = ''): array
{
    $pan = preg_match('/\d/', $pan) ? trim($pan) : '';
    $vat = preg_match('/\d/', $vat) ? trim($vat) : '';

    return $pan !== '' && $pan === $vat ? ['PAN / VAT No' => $pan] : ['PAN' => $pan, 'VAT No' => $vat];
}
