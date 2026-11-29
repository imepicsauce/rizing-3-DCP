<?php
function registerPage(bool $personal = false): void
{
    $u = user();
    [$scope, $args] = scope($u);
    $where = [$scope];
    $q = take($_GET, 'q', 150, false);
    if ($q !== '') {
        $search = [];
        foreach (['code', 'serial', 'batch', 'model', 'room', 'holder'] as $key) {
            $search[] = "$key LIKE ?";
            $args[] = '%' . $q . '%';
        }
        $where[] = '(' . implode(' OR ', $search) . ')';
    }
    foreach (['batch' => 'batch_id', 'delivery' => 'delivery_id', 'state' => 'state'] as $k => $col) {
        if (($_GET[$k] ?? '') !== '') {
            $where[] = "$col=?";
            $args[] = $k === 'state' ? choice($_GET, $k, STATES) : integer($_GET, $k);
        }
    }
    $assignment = take($_GET, 'assignment', 20, false);
    if ($assignment === 'Available') {
        $where[] = "assignment_id IS NULL AND state='Serviceable'";
    } elseif ($assignment === 'Assigned') {
        $where[] = 'assignment_id IS NOT NULL';
    } elseif ($assignment === 'Unassigned') {
        $where[] = 'assignment_id IS NULL';
    }
    $rows = rows('SELECT * FROM register_units WHERE ' . implode(' AND ', $where) . ' ORDER BY code', $args);
    $filters = field(
        'Search equipment',
        'q',
        $q,
        'search',
        false,
        'placeholder="Asset ID, serial, batch, model, room or person"',
    );
    $filters .= selectBox('Condition', 'state', ['' => 'All conditions'] + opt(STATES), $_GET['state'] ?? '');
    if (!$personal) {
        $filters .=
            selectBox(
                'Assignment',
                'assignment',
                ['' => 'All assignments'] + opt(['Assigned', 'Unassigned', 'Available']),
                $assignment,
            ) .
            selectBox(
                'Batch',
                'batch',
                ['' => 'All batches'] +
                    array_column(rows('SELECT id,code FROM batches ORDER BY code'), 'code', 'id'),
                $_GET['batch'] ?? '',
            );
    }
    $filter =
        '<form class="filters" method="get">' .
        hide('p', $personal ? 'home' : 'register') .
        (isset($_GET['delivery']) ? hide('delivery', integer($_GET, 'delivery')) : '') .
        $filters .
        '<button>Search</button>' . (count($where) > 1 ? linkTo('Clear filters', $personal ? 'home' : 'register') : '') . '</form>';
    page(
        $personal ? 'My Equipment' : 'Equipment register',
        $filter . section(count($rows) . ' units', unitTable($rows, $personal)),
        $personal ? 'home' : 'register',
    );
}
function deliveryTable(int $limit = 0, int $batch = 0): string
{
    $ds = rows(
        'SELECT d.*,b.code,COUNT(a.id) registered FROM deliveries d JOIN batches b ON b.id=d.batch_id LEFT JOIN assets a ON a.delivery_id=d.id' . ($batch ? ' WHERE d.batch_id=?' : '') . ' GROUP BY d.id,b.code ORDER BY d.received DESC,d.id DESC' .
            ($limit ? ' LIMIT ' . (int) $limit : ''),
        $batch ? [$batch] : [],
    );
    $r = [];
    foreach ($ds as $d) {
        $diff = (int) $d['registered'] - (int) $d['expected'];
        $r[] = [
            linkTo($d['ref'], 'register', ['delivery' => $d['id']]) .
            '<small>' .
            e($d['received']) .
            '</small>',
            e($d['code']),
            e($d['model']),
            e($d['registered'] . ' / ' . $d['expected']),
            $diff ? chip(sprintf('%+d units', $diff)) : 'Balanced',
            user()['role'] === 'ICT'
                ? linkTo('Add units', 'receive', ['delivery' => $d['id']]) .
                    ' · ' .
                    linkTo('Labels', 'label', ['delivery' => $d['id']])
                : '',
        ];
    }
    return table(
        ['Delivery', 'Batch', 'Equipment', 'Registered / expected', 'Difference', ''],
        $r,
        'No deliveries have been recorded.',
    );
}
function ticketTable(bool $openOnly = false, int $limit = 0, int $batch = 0): string
{
    [$scope, $args] = scope(user());
    if ($batch) {
        $scope .= ' AND r.batch_id=?';
        $args[] = $batch;
    }
    $ts = rows(
        "SELECT t.*,r.code,r.model FROM tickets t JOIN register_units r ON r.id=t.asset_id WHERE $scope" .
            ($openOnly ? " AND t.status IN ('Open','In Progress')" : '') .
            ' ORDER BY t.id DESC' .
            ($limit ? ' LIMIT ' . (int) $limit : ''),
        $args,
    );
    $r = [];
    foreach ($ts as $t) {
        $r[] = [
            linkTo('#' . $t['id'] . ' · ' . $t['code'], 'ticket', ['id' => $t['id']]),
            e($t['fault']),
            e($t['incident']),
            chip($t['status']),
        ];
    }
    return table(['Ticket / asset', 'Fault', 'Incident', 'Status'], $r, 'No tickets in this queue.');
}
function dashboard(): void
{
    $role = user()['role'];
    if ($role === 'Faculty') {
        registerPage(true);
        return;
    }
    $batch = integer(['batch' => $_GET['batch'] ?? 0], 'batch', 0);
    $arg = $batch ? ['batch' => $batch] : [];
    $clause = $batch ? ' WHERE batch_id=?' : '';
    $args = $batch ? [$batch] : [];
    $totals = array_fill_keys(STATES, 0);
    foreach (rows('SELECT state,COUNT(*) n FROM register_units' . $clause . ' GROUP BY state', $args) as $r) {
        $totals[$r['state']] = (int) $r['n'];
    }
    $total = array_sum($totals);
    $good = $totals['Serviceable'];
    $pct = $total ? round((100 * $good) / $total, 1) : null;
    $open = one(
        "SELECT COUNT(*) n FROM tickets t JOIN register_units u ON u.id=t.asset_id WHERE t.status IN ('Open','In Progress')" .
            ($batch ? ' AND u.batch_id=?' : ''),
        $args,
    )['n'];
    $batches = [0 => 'Whole school'] + array_column(rows('SELECT id,code FROM batches ORDER BY code'), 'code', 'id');
    $scopeName = $batches[$batch] ?? 'Unknown batch';
    $filter = '<form class="overview-filter">' . hide('p', 'home') .
        selectBox('Inventory scope', 'batch', $batches, $batch) . '<button>Apply</button></form>';
    $reviews = count(conditionReviewRows());
    $metric = '<section class="overview-summary" data-live="readiness"><div class="overview-top"><h2>Equipment readiness</h2>' .
        $filter . '</div><div class="overview-grid"><div class="overview-rate"><strong>' .
        ($pct === null ? '—' : e($pct) . '<small>%</small>') . '</strong><p>' .
        ($total ? e("$good of $total registered units are serviceable") : 'No registered units in this scope') .
        '</p><progress aria-label="Serviceable share of registered equipment" max="100" value="' .
        e($pct ?? 0) . '"></progress></div><div class="condition-list"><h3>Units by condition</h3>';
    foreach ($totals as $state => $n) {
        $metric .= '<a href="' . e(url('register', $arg + ['state' => $state])) .
            '" aria-label="' . e("View $n $state units in $scopeName") . '">' . chip($state) .
            '<b>' . $n . '</b><span aria-hidden="true">›</span></a>';
    }
    $metric .= '</div></div><div class="overview-foot"><span>Active fault tickets <b>' . (int)$open .
        '</b></span><small>Open and in progress · ' . e($scopeName) . '</small>' .
        ($reviews
            ? '<span class="review-flag">Conditions awaiting custodian review <b>' . $reviews . '</b></span><small>School-wide · the readiness rate may be overstated until reviewed</small>'
            : '') .
        '</div></section>';
    $body = '<p class="live-status no-print" data-live-status aria-live="polite">Live · updated ' . date('g:i:s A') . '</p>';
    $warranty = liveSection('warranty', 'Warranties ended or ending within ' . WARRANTY_WINDOW_DAYS . ' days', warrantyWatch());
    if ($role === 'ICT') {
        $body .=
            '<div class="actions">' .
            linkTo('Receive delivery', 'receive', [], 'button') .
            linkTo('Work on fault tickets', 'tickets', ['view' => 'active'], 'button light') .
            linkTo('Maintenance log', 'maintenance', [], 'button light') .
            '</div>' .
            liveSection('tickets', 'School-wide technical queue', ticketTable(true, 8)) .
            $warranty .
            liveSection('deliveries', 'Recent school-wide deliveries', deliveryTable(4)) . $metric;
    } elseif ($role === 'Property') {
        $body .=
            '<div class="actions">' .
            linkTo('Issue equipment', 'handover', [], 'button') .
            linkTo('Receive a return', 'register', ['assignment' => 'Assigned'], 'button light') .
            linkTo('Physical count', 'counts', [], 'button light') .
            linkTo('Inventory report', 'inventory', [], 'button light') .
            '</div>' .
            liveSection('condition-review', 'Condition review needed', conditionReview()) .
            $metric . liveSection('handovers', 'Recent school-wide handovers', documentTable(5));
    } else {
        $r = [];
        $stats = rows(
            'SELECT b.id,b.code,COALESCE((SELECT SUM(expected) FROM deliveries d WHERE d.batch_id=b.id),0) expected,COUNT(u.id) total,COALESCE(SUM(u.state="Serviceable"),0) good,COALESCE(SUM(u.state="For Repair"),0) repair,COALESCE(SUM(u.state="Condemned"),0) condemned FROM batches b LEFT JOIN register_units u ON u.batch_id=b.id' .
                ($batch ? ' WHERE b.id=?' : '') .
                ' GROUP BY b.id ORDER BY b.code',
            $args,
        );
        foreach ($stats as $v) {
            $line = [linkTo($v['code'], 'register', ['batch' => $v['id']]), e($v['expected']), e($v['total'])];
            foreach (array_combine(STATES, ['good', 'repair', 'condemned']) as $state => $key) {
                $line[] = linkTo((string) $v[$key], 'register', ['batch' => $v['id'], 'state' => $state]);
            }
            $r[] = $line;
        }
        $exportArgs = $batch ? ['batch' => $batch] : [];
        $body .=
            '<div class="actions">' .
            linkTo('Current inventory report', 'inventory', $exportArgs, 'button') .
            linkTo('Export inventory CSV', 'inventory_csv', $exportArgs, 'button light') .
            linkTo('Maintenance log', 'maintenance', [], 'button light') .
            '</div>' .
            $metric . liveSection('batches', 'Batch breakdown', table(['Batch', 'Expected', 'Registered', ...STATES], $r)) .
            $warranty .
            liveSection('counts', 'Annual physical inventories (Division Office submission)', countsTable());
    }
    page(
        $role === 'Head' ? 'School readiness' : ($role === 'ICT' ? 'ICT workspace' : 'Property workspace'),
        $body,
        'home',
    );
}
function documentTable(int $limit = 0): string
{
    $r = [];
    foreach (
        rows('SELECT * FROM documents ORDER BY id DESC' . ($limit ? ' LIMIT ' . (int) $limit : ''))
        as $d
    ) {
        $v = json_decode($d['snapshot'], true);
        $r[] = [
            linkTo($d['ref'], 'document', ['id' => $d['id']]),
            e($d['kind']),
            e($v['recipient']),
            e($d['issued']),
            e($d['signed_at'] ? 'Received' : 'Awaiting signed copy'),
        ];
    }
    return table(
        ['Reference', 'Form', 'Recipient', 'Issued', 'Signed copy'],
        $r,
        'No accountability documents have been issued.',
    );
}
