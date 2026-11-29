<?php
function receivePage(): void
{
    allowed('ICT');
    $id = isset($_GET['delivery']) ? integer($_GET, 'delivery') : 0;
    $d = $id
        ? one('SELECT d.*,b.code batch FROM deliveries d JOIN batches b ON b.id=d.batch_id WHERE d.id=?', [$id])
        : null;
    if ($id && !$d) {
        fail('Delivery not found.', 404);
    }
    $f = $d
        ? pairs([
            'Batch' => $d['batch'],
            'Delivery reference' => $d['ref'],
            'Model' => $d['model'],
            'Expected' => $d['expected'],
        ])
        : grid(
            field('DCP batch identifier', 'batch'),
            field('Delivery reference', 'ref'),
            field('Delivery date', 'received', date('Y-m-d'), 'date'),
            field('Quantity expected', 'expected', '1', 'number', true, 'min="1"'),
            field('Equipment category', 'category'),
            field('Make and model', 'model'),
        );
    $f .=
        selectBox('Receiving location', 'location_id', directory('locations')) .
        area('Physical units · one per line', 'units') .
        note(
            'Enter a serial number per line. For a missing serial, enter “- | reason”. To supply a permanent school asset ID, use “serial | reason | ASSET-ID”. Leave the ID blank for automatic numbering.',
        ) .
        '<details><summary>Warranty details (optional)</summary>' . grid(
            field('Warranty start', 'warranty_start', '', 'date', false),
            field('Warranty end', 'warranty_end', '', 'date', false),
        ) .
        field('Warranty details', 'warranty_notes', '', 'text', false) . '</details>';
    page(
        $id ? 'Add units to delivery' : 'Receive a delivery',
        section('Delivery details', form('review_receive', $f, 'Review units', ['delivery_id' => $id])),
        'deliveries',
    );
}
function handoverPage(): void
{
    allowed('Property');
    $mode = ($_GET['mode'] ?? '') === 'Transfer' ? 'Transfer' : 'Issue';
    $a = rows(
        "SELECT * FROM register_units WHERE state='Serviceable' AND assignment_id IS " .
            ($mode === 'Issue' ? 'NULL' : 'NOT NULL') .
            ' ORDER BY code',
    );
    $choices = '';
    foreach ($a as $v) {
        $choices .=
            '<label class="pick"><input type="checkbox" name="assets[]" value="' .
            e($v['id']) .
            '" ' .
            ((string) $v['id'] === ($_GET['id'] ?? '') ? 'checked' : '') .
            '><span><b>' .
            e($v['code']) .
            '</b> · ' .
            e($v['model']) .
            '<small>' .
            e(
                ($v['serial'] ?? 'Missing serial') .
                    ' · ' .
                    $v['room'] .
                    ' · ' .
                    ($v['holder'] ?? 'Unassigned'),
            ) .
            '</small></span></label>';
    }
    $body =
        '<div class="actions">' .
        linkTo('Issue available units', 'handover', [], $mode === 'Issue' ? 'button' : 'button light') .
        linkTo(
            'Transfer assigned units',
            'handover',
            ['mode' => 'Transfer'],
            $mode === 'Transfer' ? 'button' : 'button light',
        ) .
        '</div>';
    $f =
        '<fieldset><legend>Serviceable units</legend>' .
        field(
            'Find a unit',
            'unit_filter',
            '',
            'search',
            false,
            'data-filter placeholder="Type asset ID, serial or model"',
        ) .
        '<div class="pick-list">' .
        $choices .
        '</div></fieldset>';
    $f .= grid(
        selectBox('Accountability form', 'kind', opt(['ICS', 'PAR'])),
        field('Issue date', 'issued', date('Y-m-d'), 'date'),
        selectBox('Assignment type', 'target', opt(['Teacher', 'Laboratory'])),
        selectBox('Accountable person', 'holder', directory('people')),
        selectBox('Physical location', 'location_id', directory('locations')),
    );
    page(
        $mode === 'Issue' ? 'Issue equipment' : 'Transfer equipment',
        $body .
            section(
                'Handover details',
                $choices
                    ? form('review_issue', $f, 'Review handover', ['mode' => $mode])
                    : note('No serviceable units are eligible for this operation.'),
            ),
        'handover',
    );
}
function stageReview(string $action, array $p): string
{
    $v = $action === 'receive' ? receivingPlan($p) : handoverPlan($p);
    $token = bin2hex(random_bytes(16));
    $_SESSION['reviews'] = array_slice($_SESSION['reviews'] ?? [], -9, null, true);
    $_SESSION['reviews'][$token] = ['action' => $action, 'p' => $p, 'digest' => hash('sha256', jsonData($v))];
    return url('review', ['token' => $token]);
}
function reviewPage(): void
{
    $token = take($_GET, 'token', 32);
    $r = $_SESSION['reviews'][$token] ?? fail('Review expired. Reopen the entry form.');
    if ($r['action'] === 'receive') {
        $v = receivingPlan($r['p']);
        $d = $v['delivery'];
        $existing = $v['existing']
            ? (int) one('SELECT COUNT(*) n FROM assets WHERE delivery_id=?', [$v['existing']])['n']
            : 0;
        $body = pairs([
            'Batch' => $d['batch'],
            'Delivery' => $d['ref'],
            'Model' => $d['model'],
            'Location' => $v['location']['name'],
            'Registered after confirmation' => $existing + count($v['units']) . ' / ' . $d['expected'],
        ]);
        $list = [];
        foreach ($v['units'] as $u) {
            $list[] = [
                e($u['code'] ?: 'Automatic'),
                e($u['serial'] ?? 'Missing serial'),
                e($u['missing_reason']),
            ];
        }
        $body .= table(['Asset ID', 'Serial', 'Missing-serial reason'], $list);
        $title = 'Review receiving';
        $button = 'Confirm receipt';
    } else {
        $v = handoverPlan($r['p']);
        $body =
            pairs([
                'Operation' => $v['mode'],
                'Form' => $v['kind'],
                'Date' => $v['date'],
                'Issuer' => $v['issuer'],
                'Recipient' => $v['holder']['name'],
                'Location' => $v['loc']['name'],
                'Assignment type' => $v['target'],
            ]) . unitTable($v['units']);
        $title = 'Review handover';
        $button = 'Confirm handover';
    }
    page($title, section('Details to confirm', $body . form('confirm', '', $button, ['token' => $token])), $r['action'] === 'receive' ? 'deliveries' : 'handover');
}
function assetPage(): void
{
    $a = asset(integer($_GET, 'id'));
    $id = $a['id'];
    $u = user();
    $role = $u['role'];
    $last = one(
        'SELECT c.verified,p.name FROM conditions c JOIN users u ON u.id=c.actor JOIN people p ON p.id=u.person_id WHERE asset_id=? ORDER BY c.id DESC LIMIT 1',
        [$id],
    );
    $actions = '<div class="actions">';
    if ($role === 'Faculty') {
        $actions .= linkTo('Report a fault', 'fault', ['id' => $id], 'button');
    }
    if ($role === 'ICT') {
        $actions .= linkTo('Print asset label', 'label', ['id' => $id], 'button');
    }
    if ($role === 'Property' && $a['state'] === 'Serviceable') {
        $actions .= linkTo(
            $a['assignment_id'] ? 'Transfer unit' : 'Issue unit',
            'handover',
            ['id' => $id, 'mode' => $a['assignment_id'] ? 'Transfer' : 'Issue'],
            'button',
        );
    }
    $document = $a['document_ref'] ?? 'No active handover';
    if ($a['document_id'] && $role !== 'Faculty') {
        $document = linkTo($document, 'document', ['id' => $a['document_id']]);
    } else {
        $document = e($document);
    }
    $body = section('Current assignment', chip($a['state']) . pairs([
        'Location' => $a['room'], 'Accountable person' => $a['holder'] ?? 'Unassigned',
        'Serial number' => $a['serial'] ?? 'Missing · ' . $a['missing_reason'],
    ]) . '<p>Handover document · ' . $document . '</p>' . $actions . '</div>');
    $active = [];
    $previous = [];
    foreach (rows('SELECT id,fault,status FROM tickets WHERE asset_id=? ORDER BY id DESC', [$id]) as $t) {
        $row = [linkTo('#' . $t['id'], 'ticket', ['id' => $t['id']]), e($t['fault']), chip($t['status'])];
        if (in_array($t['status'], ['Open', 'In Progress'], true)) {
            $active[] = $row;
        } else {
            $previous[] = $row;
        }
    }
    $headers = ['Ticket', 'Fault', 'Status'];
    $body .= section('Active fault tickets', table($headers, $active, 'No active tickets for this unit.'));
    if ($previous) {
        $body .= fold('Previous fault tickets (' . count($previous) . ')', table($headers, $previous));
    }
    $body .= fold('Receipt, warranty and verification', pairs([
        'Category' => $a['category'], 'DCP batch' => $a['batch'], 'Delivery' => $a['delivery_ref'],
        'Received' => $a['received'], 'Warranty today' => warranty($a,date('Y-m-d')),
        'Warranty start' => $a['warranty_start'], 'Warranty end' => $a['warranty_end'],
        'Warranty details' => $a['warranty_notes'] ?: 'None recorded',
        'Condition verified by' => ($last['name'] ?? 'Unknown').' · '.($last['verified'] ?? ''),
    ]));
    if ($role === 'Property') {
        $body .= fold(
            'Update physical location',
            form(
                'move',
                selectBox('Physical location', 'location_id', directory('locations'), $a['location_id']) .
                    field('Reason for move or correction', 'reason'),
                'Save location',
                ['id' => $id],
            ),
        );
        $body .= fold(
            'Record official condition',
            form(
                'condition',
                selectBox('Verified condition', 'state', opt(STATES), $a['state']) .
                    field('Reason for verification or correction', 'reason'),
                'Save condition',
                ['id' => $id],
            ),
        );
        if ($a['assignment_id']) {
            $body .= fold(
                'Receive a return',
                form(
                    'return',
                    grid(
                        field('Return date', 'returned', date('Y-m-d'), 'date'),
                        selectBox('Observed return condition', 'condition', opt(STATES), $a['state']),
                        selectBox('Return location', 'location_id', directory('locations')),
                    ) .
                        field('Return or reversal reason', 'reason') .
                        note('Record an official condition verification separately if needed.'),
                    'Confirm return',
                    ['id' => $id, 'assignment_id' => $a['assignment_id']],
                ),
            );
        }
    }
    if ($role === 'ICT') {
        $body .= fold('Log preventive maintenance', workForm($a, null));
        $f =
            grid(
                field('Serial number', 'serial', $a['serial'] ?? '', 'text', false),
                field('Missing-serial reason', 'missing_reason', $a['missing_reason'], 'text', false),
                field('Warranty start', 'warranty_start', $a['warranty_start'] ?? '', 'date', false),
                field('Warranty end', 'warranty_end', $a['warranty_end'] ?? '', 'date', false),
            ) .
            field('Warranty details', 'warranty_notes', $a['warranty_notes'], 'text', false) .
            field('Correction reason', 'reason');
        $body .= fold(
            'Correct identifying or warranty details',
            form('correct', $f, 'Save correction', ['id' => $id]),
        );
    }
    if ($role !== 'Faculty') {
        $docRows = [];
        foreach (
            rows(
                'SELECT s.*,d.ref,d.snapshot FROM assignments s JOIN documents d ON d.id=s.document_id WHERE asset_id=? ORDER BY s.id DESC',
                [$id],
            )
            as $s
        ) {
            $snap = json_decode($s['snapshot'], true);
            $docRows[] = [
                linkTo($s['ref'], 'document', ['id' => $s['document_id']]),
                e($snap['recipient']),
                e($s['started']),
                e($s['ended'] ?? 'Active'),
                e($s['end_condition'] ?? '—'),
                e($s['end_reason'] ?? '—'),
            ];
        }
        $body .= fold(
            'Accountability history',
            table(
                ['Document', 'Original recipient', 'Issued', 'Ended', 'Return condition', 'Reason'],
                $docRows,
            ),
        );
    }
    $history = [];
    foreach (
        rows(
            'SELECT e.*,p.name FROM events e JOIN users u ON u.id=e.actor JOIN people p ON p.id=u.person_id WHERE e.asset_id=? ORDER BY e.id DESC',
            [$id],
        )
        as $h
    ) {
        $history[] = [e($h['occurred']), e($h['kind']), e($h['detail']), e($h['name'])];
    }
    page(
        $a['code'],
        $body . fold('Unit history', table(['Recorded', 'Event', 'Details', 'Staff'], $history)),
        $role === 'Faculty' ? 'home' : 'register',
        $a['model'],
    );
}
function workForm(array $a, ?array $t): string
{
    $f = field('Work date', 'work_date', date('Y-m-d'), 'date');
    if ($t) {
        $next = ['Open' => 'In Progress', 'In Progress' => 'Resolved', 'Resolved' => 'Closed'];
        if (!isset($next[$t['status']])) {
            return '';
        }
        $f .= selectBox(
            'Ticket status',
            'status',
            opt([$t['status'], $next[$t['status']]]),
            $next[$t['status']],
        );
    }
    $f .=
        area('Diagnostics / checks', 'diagnostics') .
        area('Action taken', 'action_taken') .
        area('Outcome', 'outcome');
    return form('work', $f, 'Record work', ['id' => $a['id'], 'ticket_id' => $t['id'] ?? 0]);
}
function ticketPage(): void
{
    $t =
        one(
            'SELECT t.*,p.name FROM tickets t JOIN users u ON u.id=t.reporter JOIN people p ON p.id=u.person_id WHERE t.id=?',
            [integer($_GET, 'id')],
        ) ?? fail('Ticket unavailable.', 404);
    $a = asset($t['asset_id']);
    $body = section(
        'Fault report',
        '<p>'.e($t['fault']).'</p>' . unitLink($a) .
            pairs([
                'Model' => $a['model'],
                'Incident date' => $t['incident'],
                'Reported by' => $t['name'],
                'Ticket status' => $t['status'],
                'Warranty at incident' => $t['warranty'],
                'Official condition' => $a['state'],
            ]),
    );
    $work = [];
    foreach (
        rows(
            'SELECT m.*,p.name FROM maintenance m JOIN users u ON u.id=m.actor JOIN people p ON p.id=u.person_id WHERE ticket_id=? ORDER BY m.id',
            [$t['id']],
        )
        as $m
    ) {
        $work[] = [
            e($m['work_date']),
            e($m['name']),
            e($m['diagnostics']),
            e($m['action_taken']),
            e($m['outcome']),
        ];
    }
    $body .= section('Technical work', table(['Date', 'Staff', 'Diagnostics', 'Action', 'Outcome'], $work));
    if (user()['role'] === 'ICT' && $t['status'] !== 'Closed') {
        $body .= section('Update ticket', workForm($a, $t));
    }
    page('Ticket #' . $t['id'] . ' · ' . $a['code'], $body, 'tickets');
}
function labelPage(): void
{
    allowed('ICT');
    $base = rtrim(getenv('BASE_URL') ?: 'http://localhost:8080', '/');
    $units = isset($_GET['delivery'])
        ? rows('SELECT * FROM register_units WHERE delivery_id=? ORDER BY code', [integer($_GET, 'delivery')])
        : [asset(integer($_GET, 'id'))];
    if (!$units) {
        fail('No units for these labels.', 404);
    }
    $body =
        '<div class="no-print">' .
        printButton(count($units) === 1 ? 'Print label' : 'Print labels') .
        note('Use 100% scale. Each QR opens its permanent unit record after sign-in.') .
        '</div><div class="label-sheet">';
    foreach ($units as $a) {
        $body .=
            '<article class="asset-label"><div data-qr="' .
            e($base . '/' . url('asset', ['id' => $a['id']])) .
            '"></div><div><small>DTech · School asset</small><b>' .
            e($a['code']) .
            '</b><span>' .
            e($a['model']) .
            '</span></div></article>';
    }
    page('Asset labels', $body . '</div>', 'register');
}
function documentPage(): void
{
    allowed('ICT', 'Property', 'Head');
    $d =
        one('SELECT * FROM documents WHERE id=?', [integer($_GET, 'id')]) ?? fail('Document unavailable.', 404);
    $s = json_decode($d['snapshot'], true);
    $ics = $d['kind'] === 'ICS';
    $title = $ics ? 'Inventory Custodian Slip' : 'Property Acknowledgement Receipt';
    $body =
        '<div class="actions no-print">' .
        printButton('Print ' . $d['kind']) .
        '<span>' .
        e($d['signed_at'] ? 'Signed copy received · ' . $d['signed_at'] : 'Awaiting signed copy') .
        '</span>';
    if (!$d['signed_at'] && user()['role'] === 'Property') {
        $body .= form('signed', '', 'Record signed copy received', ['id' => $d['id']]);
    }
    $rows = [];
    foreach (
        rows('SELECT snapshot FROM document_lines WHERE document_id=? ORDER BY asset_id', [$d['id']])
        as $l
    ) {
        $a = json_decode($l['snapshot'], true);
        $rows[] = $ics
            ? [e($a['code']), e($a['model']), e($a['serial'] ?? 'Missing'), e($a['state'])]
            : [
                e($a['code']),
                e($a['category'] . ' · ' . $a['model']),
                e($a['batch']),
                e($a['serial'] ?? 'Missing'),
                '1',
            ];
    }
    $body .=
        '</div><article class="paper ' .
        ($ics ? 'ics' : 'par') .
        '"><div class="paper-head"><b>' .
        e($s['school']) .
        '</b><strong>' .
        e($d['kind']) .
        '</strong></div><h2>' .
        e($title) .
        '</h2>' .
        note('Sample school layout · subject to local approval') .
        pairs([
            'Document reference' => $d['ref'],
            'Issue date' => $d['issued'],
            $ics ? 'Entrusted to' : 'Accountable recipient' => $s['recipient'],
            'Assigned location' => $s['location'],
            'Assignment type' => $s['target'],
        ]) .
        table(
            $ics
                ? ['Asset ID', 'Item description', 'Serial', 'Issue condition']
                : ['Property ID', 'Property description', 'Batch', 'Serial', 'Quantity'],
            $rows,
        );
    $sign = [
        $ics ? 'Issued by' : 'Released by' => $s['issuer'],
        $ics ? 'Received by' : 'Acknowledged by' => $s['recipient'],
        'School signatory' => $s['signatory'],
    ];
    $body .= '<div class="signatures">';
    foreach ($sign as $label => $name) {
        $body .= '<div><b>' . e($name) . '</b><small>' . e($label) . ' · signature / date</small></div>';
    }
    page($d['ref'], $body . '</div></article>', 'documents');
}
