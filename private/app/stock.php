<?php
function receivingPlan(array $p): array
{
    allowed('ICT');
    $existing = integer($p, 'delivery_id', 0);
    if ($existing) {
        $d =
            one('SELECT d.*,b.code batch FROM deliveries d JOIN batches b ON b.id=d.batch_id WHERE d.id=?', [
                $existing,
            ]) ?? fail('Unknown delivery.');
    } else {
        $d = [
            'batch' => take($p, 'batch', 100),
            'ref' => take($p, 'ref', 100),
            'received' => pastDay($p, 'received'),
            'category' => take($p, 'category', 100),
            'model' => take($p, 'model'),
            'expected' => integer($p, 'expected', 1, 1000000),
        ];
    }
    $loc = location(integer($p, 'location_id'));
    $start = day($p, 'warranty_start', true);
    $end = day($p, 'warranty_end', true);
    if ($end && $end < ($start ?? $d['received'])) {
        fail('Warranty end precedes the start of coverage.');
    }
    $units = [];
    $serials = [];
    $codes = [];
    $lines = preg_split('/\R/', take($p, 'units', 100000));
    if (count($lines) > 500) {
        fail('Review up to 500 units at a time.');
    }
    foreach ($lines as $n => $line) {
        if (trim($line) === '') {
            continue;
        }
        $parts = array_map('trim', explode('|', $line));
        if (count($parts) > 3) {
            fail('Too many columns on line ' . ($n + 1) . '.');
        }
        [$serial, $reason, $code] = array_pad($parts, 3, '');
        if ($serial === '-') {
            $serial = '';
        }
        if ($serial === '' && $reason === '') {
            fail('Missing serial on line ' . ($n + 1) . '. Enter a documented reason.');
        }
        if (strlen($serial) > 120 || strlen($reason) > 255) {
            fail('Serial or missing-serial reason is too long.');
        }
        if ($code !== '' && !preg_match('/^[A-Z0-9][A-Z0-9._-]{0,63}$/D', $code)) {
            fail('Use uppercase letters, numbers, dots, underscores or hyphens for the asset ID.');
        }
        if (
            $serial !== '' &&
            (isset($serials[strtolower($serial)]) || one('SELECT id FROM assets WHERE serial=?', [$serial]))
        ) {
            fail('Duplicate serial on line ' . ($n + 1) . ": $serial");
        }
        if ($code !== '' && (isset($codes[$code]) || one('SELECT id FROM assets WHERE code=?', [$code]))) {
            fail('Duplicate asset ID on line ' . ($n + 1) . ": $code");
        }
        $serials[strtolower($serial)] = true;
        $codes[$code] = true;
        $units[] = ['serial' => $serial === '' ? null : $serial, 'missing_reason' => $reason, 'code' => $code];
    }
    if (!$units) {
        fail('Enter at least one physical unit.');
    }
    return [
        'delivery' => $d,
        'existing' => $existing,
        'location' => $loc,
        'units' => $units,
        'warranty_start' => $start,
        'warranty_end' => $end,
        'warranty_notes' => take($p, 'warranty_notes', 255, false),
    ];
}
function receive(array $p): string
{
    $plan = receivingPlan($p);
    $d = $plan['delivery'];
    $did = $plan['existing'];
    if (!$did) {
        sql('INSERT INTO batches(code) VALUES(?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)', [$d['batch']]);
        $batch = (int) db()->lastInsertId();
        unset($d['batch']);
        $did = add('deliveries', ['batch_id' => $batch] + $d);
    }
    foreach ($plan['units'] as $unit) {
        if ($unit['code'] === '') {
            do {
                $code = sprintf('DCP-%06d', nextNumber('asset'));
            } while (one('SELECT id FROM assets WHERE code=?', [$code]));
            $unit['code'] = $code;
        }
        $id = add(
            'assets',
            $unit + [
                'delivery_id' => $did,
                'location_id' => $plan['location']['id'],
                'warranty_start' => $plan['warranty_start'],
                'warranty_end' => $plan['warranty_end'],
                'warranty_notes' => $plan['warranty_notes'],
            ],
        );
        add('conditions', [
            'asset_id' => $id,
            'state' => 'Serviceable',
            'actor' => user()['id'],
            'reason' => 'Verified at receipt',
        ]);
        event($id, 'Received', $d['ref'] . ' · ' . $plan['location']['name'] . ' · Serviceable');
    }
    return url('register', ['delivery' => $did]);
}
function handoverPlan(array $p, bool $lock = false): array
{
    allowed('Property');
    $selections = $p['assets'] ?? [];
    if (!is_array($selections) || !count($selections) || count($selections) > 300) {
        fail('Select 1–300 assets.');
    }
    $ids = [];
    foreach ($selections as $v) {
        $ids[] = integer(['asset' => $v], 'asset');
    }
    $ids = array_unique($ids);
    sort($ids);
    $mode = choice($p, 'mode', ['Issue', 'Transfer']);
    $kind = choice($p, 'kind', ['ICS', 'PAR']);
    $target = choice($p, 'target', ['Teacher', 'Laboratory']);
    $loc = location(integer($p, 'location_id'));
    $holder = person(integer($p, 'holder'));
    $date = pastDay($p, 'issued');
    if ($target === 'Laboratory' && !$loc['laboratory']) {
        fail('Choose a laboratory location for a laboratory handover.');
    }
    $units = [];
    foreach ($ids as $id) {
        $a = $lock ? lockedAsset($id) : asset($id);
        if ($a['state'] !== 'Serviceable') {
            fail($a['code'] . ' is ' . $a['state'] . ' and cannot be issued.', 409);
        }
        if (($mode === 'Issue') !== empty($a['assignment_id'])) {
            fail($a['code'] . ' has changed assignment status. Review the register.', 409);
        }
        $latest = one('SELECT MAX(ended) last_end FROM assignments WHERE asset_id=?', [$id])['last_end'];
        if ($date < max($a['received'], $a['started'] ?? '', $latest ?? '')) {
            fail('Issue date precedes the receipt or a recorded handover.');
        }
        $units[] = $a;
    }
    return compact('mode', 'kind', 'target', 'loc', 'holder', 'date', 'units') + [
        'school' => settings(),
        'issuer' => user()['name'],
    ];
}
function issue(array $p): string
{
    $v = handoverPlan($p, true);
    $kind = $v['kind'];
    $s = $v['school'];
    $ref = sprintf('%s-%s-%s-%06d', $s['prefix'], $kind, substr($v['date'], 0, 4), nextNumber('document'));
    $snapshot = [
        'school' => $s['school'],
        'signatory' => $s['signatory'],
        'recipient' => $v['holder']['name'],
        'location' => $v['loc']['name'],
        'target' => $v['target'],
        'issuer' => $v['issuer'],
    ];
    $doc = add('documents', [
        'ref' => $ref,
        'kind' => $kind,
        'issued' => $v['date'],
        'issuer' => user()['id'],
        'snapshot' => jsonData($snapshot),
    ]);
    foreach ($v['units'] as $a) {
        if ($a['assignment_id']) {
            sql('UPDATE assignments SET ended=?,end_reason=?,end_condition=? WHERE id=?', [
                $v['date'],
                "Transferred under $ref",
                $a['state'],
                $a['assignment_id'],
            ]);
        }
        add('document_lines', [
            'asset_id' => $a['id'],
            'document_id' => $doc,
            'snapshot' => jsonData(
                array_intersect_key(
                    $a,
                    array_flip(['code', 'serial', 'model', 'category', 'batch', 'state', 'missing_reason']),
                ),
            ),
        ]);
        add('assignments', [
            'asset_id' => $a['id'],
            'document_id' => $doc,
            'holder' => $v['holder']['id'],
            'destination' => $v['loc']['id'],
            'target' => $v['target'],
            'started' => $v['date'],
        ]);
        sql('UPDATE assets SET location_id=? WHERE id=?', [$v['loc']['id'], $a['id']]);
        event(
            $a['id'],
            $v['mode'] === 'Issue' ? 'Issued' : 'Transferred',
            "$ref · " . $v['holder']['name'] . ' · ' . $v['loc']['name'] . ' · ' . $v['date'],
        );
    }
    return url('document', ['id' => $doc]);
}
function returnUnit(array $p): string
{
    allowed('Property');
    $a = lockedAsset(integer($p, 'id'));
    if (!$a['assignment_id'] || (int) $a['assignment_id'] !== integer($p, 'assignment_id')) {
        fail('This assignment has already changed.', 409);
    }
    $date = pastDay($p, 'returned');
    if ($date < $a['started']) {
        fail('Return date precedes the issue date.');
    }
    $reason = take($p, 'reason', 255);
    $state = choice($p, 'condition', STATES);
    $loc = location(integer($p, 'location_id'));
    sql('UPDATE assignments SET ended=?,end_reason=?,end_condition=? WHERE id=?', [
        $date,
        $reason,
        $state,
        $a['assignment_id'],
    ]);
    sql('UPDATE assets SET location_id=? WHERE id=?', [$loc['id'], $a['id']]);
    event(
        $a['id'],
        'Returned',
        $a['document_ref'] . ' · ' . $a['holder'] . " · $date · $state · " . $loc['name'] . " · $reason",
    );
    return url('asset', ['id' => $a['id']]);
}
function conditionChange(array $p): string
{
    allowed('Property');
    $a = lockedAsset(integer($p, 'id'));
    $state = choice($p, 'state', STATES);
    $reason = take($p, 'reason', 255);
    sql('UPDATE assets SET state=? WHERE id=?', [$state, $a['id']]);
    add('conditions', [
        'asset_id' => $a['id'],
        'state' => $state,
        'reason' => $reason,
        'actor' => user()['id'],
    ]);
    event($a['id'], 'Condition verified', $a['state'] . " → $state · $reason");
    return url('asset', ['id' => $a['id']]);
}
function correctUnit(array $p): string
{
    allowed('ICT');
    $a = lockedAsset(integer($p, 'id'));
    $serial = take($p, 'serial', 120, false);
    $missing = take($p, 'missing_reason', 255, false);
    if ($serial === '' && $missing === '') {
        fail('Document the missing serial.');
    }
    $start = day($p, 'warranty_start', true);
    $end = day($p, 'warranty_end', true);
    if ($end && $end < ($start ?? $a['received'])) {
        fail('Check the warranty dates.');
    }
    $notes = take($p, 'warranty_notes', 255, false);
    $reason = take($p, 'reason', 255);
    sql(
        'UPDATE assets SET serial=?,missing_reason=?,warranty_start=?,warranty_end=?,warranty_notes=? WHERE id=?',
        [$serial === '' ? null : $serial, $missing, $start, $end, $notes, $a['id']],
    );
    $fields = array_flip(['serial', 'missing_reason', 'warranty_start', 'warranty_end', 'warranty_notes']);
    event(
        $a['id'],
        'Unit details corrected',
        $reason .
            ' · Before ' .
            jsonData(array_intersect_key($a, $fields)) .
            ' · After ' .
            jsonData(array_intersect_key(asset($a['id']), $fields)),
    );
    return url('asset', ['id' => $a['id']]);
}
