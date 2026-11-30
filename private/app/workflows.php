<?php
require_once __DIR__ . '/stock.php';
function ticketOpen(array $p): string
{
    allowed('Faculty');
    $a = lockedAsset(integer($p, 'id'));
    $date = pastDay($p, 'incident');
    if ($date < $a['received']) {
        fail('Incident precedes receipt.');
    }
    $fault = take($p, 'fault', 4000);
    $id = add('tickets', [
        'asset_id' => $a['id'],
        'reporter' => user()['id'],
        'incident' => $date,
        'fault' => $fault,
        'warranty' => warranty($a, $date),
    ]);
    event($a['id'], 'Fault reported', "Ticket #$id · $fault");
    return url('ticket', ['id' => $id]);
}
function workLog(array $p): string
{
    allowed('ICT');
    $ticket = null;
    $tid = integer($p, 'ticket_id', 0);
    if ($tid) {
        $ticket = one('SELECT * FROM tickets WHERE id=? FOR UPDATE', [$tid]) ?? fail('Unknown ticket.');
    }
    $a = lockedAsset($ticket ? (int) $ticket['asset_id'] : integer($p, 'id'));
    $date = pastDay($p, 'work_date');
    if ($date < ($ticket['incident'] ?? $a['received'])) {
        fail('Work date precedes the incident or receipt.');
    }
    $diagnostics = take($p, 'diagnostics', 4000);
    $action = take($p, 'action_taken', 4000);
    $outcome = take($p, 'outcome', 4000);
    $label = 'Preventive maintenance';
    if ($ticket) {
        $next = ['Open' => 'In Progress', 'In Progress' => 'Resolved', 'Resolved' => 'Closed'];
        $status = choice(
            $p,
            'status',
            array_values(array_unique([$ticket['status'], $next[$ticket['status']] ?? $ticket['status']])),
        );
        if ($ticket['status'] === 'Closed') {
            fail('This ticket is closed.');
        }
        sql('UPDATE tickets SET status=? WHERE id=?', [$status, $tid]);
        $label = "Ticket #$tid · $status";
    }
    add('maintenance', [
        'asset_id' => $a['id'],
        'ticket_id' => $tid ?: null,
        'actor' => user()['id'],
        'work_date' => $date,
        'diagnostics' => $diagnostics,
        'action_taken' => $action,
        'outcome' => $outcome,
    ]);
    event($a['id'], $label, "$date · $diagnostics · $action · $outcome");
    return $tid ? url('ticket', ['id' => $tid]) : url('asset', ['id' => $a['id']]);
}
function countSession(int $id, bool $write = false): array
{
    $c =
        one('SELECT * FROM counts WHERE id=?' . ($write ? ' FOR UPDATE' : ''), [$id]) ??
        fail('Count not found.', 404);
    if ($write && $c['finalized']) {
        fail('This count has been finalized.', 409);
    }
    return $c;
}
function startCount(array $p): string
{
    allowed('Property');
    $year = integer($p, 'report_year', 2000, 2199);
    $date = pastDay($p, 'count_date');
    $id = add('counts', [
        'report_year' => $year,
        'count_date' => $date,
        'school' => settings()['school'],
        'started_by' => user()['id'],
    ]);
    sql(
        "INSERT INTO observations(count_id,asset_id,code,expected,batch,model,serial,holder,room,state,finding)
        SELECT ?,id,code,1,batch,model,serial,COALESCE(holder,''),room,state,'Unverified' FROM register_units WHERE received<=?",
        [$id, $date],
    );
    event(null, 'Count started', "Count #$id · $date · reporting year $year");
    return url('count', ['id' => $id]);
}
function observe(array $p): string
{
    allowed('Property');
    $id = integer($p, 'id');
    countSession($id, true);
    $scan = take($p, 'code', 2048);
    // A scanned label is a full URL. Accept it whatever host it was printed under
    // (localhost or the PC's network address); only the asset query matters.
    if (preg_match('#^https?://#i', $scan)) {
        parse_str((string) parse_url($scan, PHP_URL_QUERY), $query);
        if (($query['p'] ?? '') !== 'asset') {
            fail('Scan a school asset label or enter the asset ID.');
        }
        $code = asset(integer($query, 'id'))['code'];
    } else {
        $code = take($p, 'code', 64);
    }
    $r = one('SELECT * FROM observations WHERE count_id=? AND code=?', [$id, $code]);
    $mode = choice($p, 'mode', ['Observed', 'Missing', 'Review']);
    $note = take($p, 'review', 255, $mode !== 'Observed');
    if ($mode === 'Review') {
        if (!$r) {
            fail('Record an observation first.');
        }
        sql('UPDATE observations SET review=? WHERE id=?', [$note, $r['id']]);
    } else {
        $room = $mode === 'Observed' ? location(integer($p, 'location_id'))['name'] : null;
        $state = $mode === 'Observed' ? choice($p, 'state', STATES) : null;
        if (!$r) {
            if ($mode === 'Missing') {
                fail('Only an expected unit can be marked missing.');
            }
            $a = one('SELECT * FROM register_units WHERE code=?', [$code]);
            $rid = add('observations', [
                'count_id' => $id,
                'asset_id' => $a['id'] ?? null,
                'code' => $code,
                'expected' => 0,
                'batch' => $a['batch'] ?? 'Unregistered',
                'model' => $a['model'] ?? 'Unknown',
                'serial' => $a['serial'] ?? null,
                'holder' => '',
                'room' => '',
                'state' => '',
                'finding' => 'Unexpected',
            ]);
        } else {
            $rid = $r['id'];
        }
        if ($mode === 'Missing' && !($r['expected'] ?? false)) {
            fail('Only an expected unit can be marked missing.');
        }
        $finding = match (true) {
            $mode === 'Missing' => 'Missing',
            !($r['expected'] ?? false) => 'Unexpected',
            $room !== $r['room'] || $state !== $r['state'] => 'Mismatch',
            default => 'Matched',
        };
        sql(
            'UPDATE observations SET observed_room=?,observed_state=?,finding=?,review=?,observer=?,observed_at=NOW() WHERE id=?',
            [$room, $state, $finding, $note, user()['id'], $rid],
        );
    }
    event(
        $r['asset_id'] ?? ($a['id'] ?? null),
        'Count observation',
        "Count #$id · $code · $mode · " .
            ($finding ?? '') .
            ' · ' .
            ($room ?? '') .
            ' · ' .
            ($state ?? '') .
            " · $note",
    );
    return url('count', ['id' => $id]);
}
function finalizeCount(array $p): string
{
    allowed('Property');
    $id = integer($p, 'id');
    countSession($id, true);
    choice($p, 'confirm', ['yes']);
    sql('UPDATE counts SET finalized=NOW(),closed_by=? WHERE id=?', [user()['id'], $id]);
    event(null, 'Count finalized', "Count #$id");
    return url('report', ['id' => $id]);
}
function administration(string $action, array $p): string
{
    adminOnly();
    switch ($action) {
        case 'school':
            $before = settings();
            sql('UPDATE settings SET school=?,signatory=?,prefix=?,report_year=? WHERE id=1', [
                take($p, 'school'),
                take($p, 'signatory'),
                take($p, 'prefix', 25),
                integer($p, 'report_year', 2000, 2199),
            ]);
            $detail = jsonData($before) . ' → ' . jsonData(settings());
            break;
        case 'person':
            $detail = 'Person #' . add('people', ['name' => take($p, 'name')]);
            break;
        case 'room':
            $detail =
                'Location #' .
                add('locations', ['name' => take($p, 'name'), 'laboratory' => (int) isset($p['laboratory'])]);
            break;
        case 'rename':
            $table = choice($p, 'entity', ['people', 'locations']);
            $id = integer($p, 'id');
            $old = ($table === 'people' ? person($id) : location($id))['name'];
            $name = take($p, 'name');
            sql("UPDATE $table SET name=? WHERE id=?", [$name, $id]);
            $detail = "$table #$id · $old → $name";
            break;
        case 'account':
            $role = choice($p, 'role', array_keys(ROLES));
            $pw = take($p, 'password', 72);
            if (strlen($pw) < 12) {
                fail('Use a password of 12–72 bytes.');
            }
            $detail =
                'Account #' .
                add('users', [
                    'login' => take($p, 'login', 100),
                    'role' => $role,
                    'person_id' => person(integer($p, 'person_id'))['id'],
                    'admin' => (int) ($role === 'ICT' && isset($p['admin'])),
                    'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
                ]);
            break;
        case 'manage':
            $id = integer($p, 'user_id');
            $op = choice($p, 'operation', [
                'Enable',
                'Disable',
                'Reset password',
                'Grant administration',
                'Remove administration',
            ]);
            $u = one('SELECT * FROM users WHERE id=? FOR UPDATE', [$id]) ?? fail('Unknown user.');
            if ($id == user()['id'] && in_array($op, ['Disable', 'Remove administration'])) {
                fail('Keep your own administrator access.');
            }
            if ($op === 'Reset password') {
                $pw = take($p, 'password', 72);
                if (strlen($pw) < 12) {
                    fail('Use a password of 12–72 bytes.');
                }
                sql('UPDATE users SET password_hash=? WHERE id=?', [password_hash($pw, PASSWORD_DEFAULT), $id]);
            } elseif (in_array($op, ['Enable', 'Disable'])) {
                sql('UPDATE users SET enabled=? WHERE id=?', [(int) ($op === 'Enable'), $id]);
            } else {
                if ($u['role'] !== 'ICT') {
                    fail('Only ICT accounts can administer the school.');
                }
                sql('UPDATE users SET admin=? WHERE id=?', [(int) ($op === 'Grant administration'), $id]);
            }
            $detail = "Account #$id · $op";
            break;
        case 'lab_access':
            $uid = integer($p, 'user_id');
            $loc = location(integer($p, 'location_id'));
            $op = choice($p, 'operation', ['Grant', 'Revoke']);
            if (!$loc['laboratory'] || !one("SELECT id FROM users WHERE role='Faculty' AND id=?", [$uid])) {
                fail('Select a faculty account and a laboratory.');
            }
            if ($op === 'Grant') {
                sql('INSERT INTO lab_access VALUES(?,?) ON DUPLICATE KEY UPDATE user_id=user_id', [
                    $uid,
                    $loc['id'],
                ]);
            } else {
                sql('DELETE FROM lab_access WHERE user_id=? AND location_id=?', [$uid, $loc['id']]);
            }
            $detail = "Account #$uid · $op · " . $loc['name'];
            break;
        default:
            fail('Unknown action.', 404);
    }
    event(null, 'Administration · ' . $action, $detail);
    return url('settings');
}
function dispatchAction(string $action, array $p): string
{
    switch ($action) {
        case 'receive':
            return receive($p);
        case 'issue':
            return issue($p);
        case 'return':
            return returnUnit($p);
        case 'move':
            allowed('Property');
            $a = lockedAsset(integer($p, 'id'));
            $loc = location(integer($p, 'location_id'));
            $reason = take($p, 'reason', 255);
            sql('UPDATE assets SET location_id=? WHERE id=?', [$loc['id'], $a['id']]);
            event($a['id'], 'Location updated', $a['room'] . ' → ' . $loc['name'] . ' · ' . $reason);
            return url('asset', ['id' => $a['id']]);
        case 'condition':
            return conditionChange($p);
        case 'correct':
            return correctUnit($p);
        case 'ticket_open':
            return ticketOpen($p);
        case 'work':
            return workLog($p);
        case 'start_count':
            return startCount($p);
        case 'observe':
            return observe($p);
        case 'finalize':
            return finalizeCount($p);
        case 'signed':
            allowed('Property');
            $id = integer($p, 'id');
            if (
                !sql('UPDATE documents SET signed_at=NOW(),signed_by=? WHERE id=? AND signed_at IS NULL', [
                    user()['id'],
                    $id,
                ])->rowCount()
            ) {
                fail('Document unavailable or already signed.', 409);
            }
            event(null, 'Signed copy received', "Document #$id");
            return url('document', ['id' => $id]);
        default:
            return administration($action, $p);
    }
}
