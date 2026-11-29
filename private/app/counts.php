<?php
function countsTable(): string
{
    $r = [];
    foreach (
        rows(
            'SELECT c.*,COALESCE(SUM(o.expected),0) expected,COALESCE(SUM(o.expected=1 AND o.observed_at IS NOT NULL AND o.finding<>"Missing"),0) observed FROM counts c LEFT JOIN observations o ON o.count_id=c.id GROUP BY c.id ORDER BY c.id DESC',
        )
        as $c
    ) {
        $r[] = [
            linkTo('Count #' . $c['id'], $c['finalized'] ? 'report' : 'count', ['id' => $c['id']]),
            e($c['report_year']),
            e($c['count_date']),
            e($c['observed'] . ' / ' . $c['expected']),
            chip($c['finalized'] ? 'Finalized' : 'In progress'),
        ];
    }
    return table(
        ['Count', 'Reporting year', 'Count date', 'Observed / expected', 'Status'],
        $r,
        'No physical counts have been started.',
    );
}
function countsPage(): void
{
    allowed('Property', 'Head', 'ICT');
    $body = section('Recorded counts', countsTable());
    if (user()['role'] === 'Property') {
        $body .= section(
            'Start a physical count',
            form(
                'start_count',
                grid(
                    field('Reporting year', 'report_year', (string) settings()['report_year'], 'number'),
                    field('Count date', 'count_date', date('Y-m-d'), 'date'),
                ) .
                    note(
                        'Starting captures the current register for units received by the count date. Start before fieldwork so the baseline reflects the units staff will verify.',
                    ),
                'Capture expected inventory',
            ),
        );
    }
    page('Physical counts', $body, 'counts');
}
function countRows(int $id): array
{
    return rows(
        'SELECT o.*,p.name observer_name FROM observations o LEFT JOIN users u ON u.id=o.observer LEFT JOIN people p ON p.id=u.person_id WHERE count_id=? ORDER BY batch,code',
        [$id],
    );
}
function batchSummary(array $rows): array
{
    $b = [];
    foreach ($rows as $r) {
        $v = $b[$r['batch']] ?? [
            'Expected' => 0,
            'Observed' => 0,
            'Serviceable' => 0,
            'For Repair' => 0,
            'Condemned' => 0,
            'Discrepancies' => 0,
        ];
        if ($r['expected']) {
            $v['Expected']++;
            $v[$r['state']]++;
        }
        if ($r['observed_room'] !== null) {
            $v['Observed']++;
        }
        if ($r['finding'] !== 'Matched') {
            $v['Discrepancies']++;
        }
        $b[$r['batch']] = $v;
    }
    return $b;
}
function csvLine($stream, array $cells): void
{
    $safe = [];
    foreach ($cells as $v) {
        $s = (string) $v;
        if (preg_match('/^[\s\x{FEFF}]*[=+@\-]|^[\t\r\n]/u', $s)) {
            $s = "'" . $s;
        }
        $safe[] = $s;
    }
    fputcsv($stream, $safe, ',', '"', '', "\r\n");
}
function reportCsv(array $c, array $rows): void
{
    if (!$c['finalized']) {
        fail('Finalize the count before exporting.', 409);
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header(
        'Content-Disposition: attachment; filename="DCP-' . $c['report_year'] . '-count-' . $c['id'] . '.csv"',
    );
    $f = fopen('php://output', 'w');
    fwrite($f, "\xEF\xBB\xBF");
    csvLine($f, ['Annual DCP physical inventory · working format pending Division Office verification']);
    csvLine($f, ['School', 'Report year', 'Count date', 'Finalized', 'Count ID']);
    csvLine($f, [$c['school'], $c['report_year'], $c['count_date'], $c['finalized'], $c['id']]);
    csvLine($f, []);
    csvLine($f, ['Batch', 'Expected', 'Observed', ...STATES, 'Discrepancies']);
    foreach (batchSummary($rows) as $name => $stats) {
        csvLine($f, [$name, ...array_values($stats)]);
    }
    csvLine($f, []);
    csvLine($f, [
        'Asset ID',
        'Batch',
        'Model',
        'Serial',
        'Accountable person',
        'Expected location',
        'Official condition at count',
        'Observed location',
        'Observed condition',
        'Finding',
        'Review',
        'Observer',
        'Recorded',
    ]);
    foreach ($rows as $r) {
        csvLine(
            $f,
            array_map(fn($k) => $r[$k], [
                'code',
                'batch',
                'model',
                'serial',
                'holder',
                'room',
                'state',
                'observed_room',
                'observed_state',
                'finding',
                'review',
                'observer_name',
                'observed_at',
            ]),
        );
    }
    fclose($f);
}
function countPage(string $route): void
{
    allowed('Property', 'Head', 'ICT');
    $id = integer($_GET, 'id');
    $c = countSession($id);
    $rows = countRows($id);
    if ($route === 'csv') {
        reportCsv($c, $rows);
        return;
    }
    $closed = !!$c['finalized'];
    $editable = !$closed && user()['role'] === 'Property';
    $expected = count(array_filter($rows, fn($r) => $r['expected']));
    $seen = count(array_filter($rows, fn($r) => $r['expected'] && $r['observed_room'] !== null));
    $exceptions = count(array_filter($rows, fn($r) => $r['finding'] !== 'Matched'));
    $body =
        '<div class="report-head"><h2>' .
        e($c['school']) .
        '</h2>' .
        ($closed ? note('Annual DCP physical inventory · working format pending Division Office verification') : '') .
        pairs([
            'Reporting year' => $c['report_year'],
            'Count date' => $c['count_date'],
            'Count status' => $closed ? 'Finalized · '.$c['finalized'] : 'In progress',
            'Expected units seen' => "$seen / $expected",
            'Discrepancies' => $exceptions,
        ]) .
        '</div>';
    if ($closed) {
        $body .=
            '<div class="actions no-print">' .
            printButton('Print annual report') .
            linkTo('Export CSV', 'csv', ['id' => $id], 'button light') .
            '</div>';
    }
    if ($editable) {
        $f =
            field('Scan or type asset ID', 'code', '', 'text', true, 'list="expected-codes" data-scan') .
            '<datalist id="expected-codes">';
        foreach ($rows as $r) {
            $f .=
                '<option value="' .
                e($r['code']) .
                '" data-url="' .
                e(
                    rtrim(getenv('BASE_URL') ?: 'http://localhost:8080', '/') .
                        '/' .
                        url('asset', ['id' => $r['asset_id']]),
                ) .
                '">' .
                e($r['model']) .
                '</option>';
        }
        $f .= '</datalist>';
        $f .=
            grid(
                selectBox('Observation', 'mode', opt(['Observed', 'Missing', 'Review'])),
                selectBox('Observed location', 'location_id', directory('locations')),
                selectBox('Observed condition', 'state', opt(STATES)),
            ) . field('Review note · required for Missing or Review', 'review', '', 'text', false);
        $body .= section('Record observation', form('observe', $f, 'Save observation', ['id' => $id]));
    }
    $b = [];
    foreach (batchSummary($rows) as $batch => $stats) {
        $b[] = [e($batch), ...array_values($stats)];
    }
    $body .= section('Batch totals', table(['Batch', 'Expected', 'Observed', ...STATES, 'Discrepancies'], $b));
    // Bring unresolved observations to the top while preserving batch/code order within each group.
    usort($rows, fn($a, $b) => ($a['finding'] === 'Matched') <=> ($b['finding'] === 'Matched'));
    $list = [];
    foreach ($rows as $r) {
        $list[] = [
            '<b>' .
            e($r['code']) .
            '</b><small>' .
            e($r['model'] . ' · ' . ($r['serial'] ?? 'Serial unknown')) .
            '</small>',
            e($r['batch']) . '<small>' . e($r['holder'] ?: 'Unassigned') . '</small>',
            e($r['room'] ?: '—') . '<small>' . e($r['state']) . '</small>',
            e($r['observed_room'] ?? '—') . '<small>' . e($r['observed_state']) . '</small>',
            chip($r['finding']) . '<small>' . e($r['review']) . '</small>',
        ];
    }
    $body .= section(
        'Unit observations',
        ($exceptions ? note('Discrepancies are listed first.') : '') . table(['Asset / serial', 'Batch / person', 'Expected', 'Observed', 'Finding / review'], $list),
    );
    if ($editable) {
        $body .= fold(
            'Finalize this count',
            form(
                'finalize',
                note('Finalization preserves all observations and outstanding discrepancies.') .
                    checkBox("I reviewed the count and its $exceptions discrepancies.", 'confirm', 'yes', true),
                'Finalize annual count',
                ['id' => $id],
            ),
        );
    }
    page(($closed ? 'Annual inventory report' : 'Physical count') . ' #' . $id, $body, 'counts');
}
