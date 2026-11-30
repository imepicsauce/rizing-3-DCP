<?php
function settingsPage(): void
{
    adminOnly();
    $s = settings();
    $people = directory('people');
    $locs = directory('locations');
    $users = rows(
        'SELECT u.id,u.login,u.role,u.enabled,u.admin,p.name FROM users u JOIN people p ON p.id=u.person_id ORDER BY u.login',
    );
    $accounts = array_column($users, 'login', 'id');
    $faculty = array_column(array_filter($users, fn($u) => $u['role'] === 'Faculty'), 'login', 'id');
    $settingsForm = fold(
        'School settings',
        form(
            'school',
            grid(
                field('School name', 'school', $s['school']),
                field('School signatory', 'signatory', $s['signatory']),
                field('Document prefix', 'prefix', $s['prefix']),
                field('Default reporting year', 'report_year', (string) $s['report_year'], 'number'),
            ),
            'Save settings',
        ),
    );
    $r = [];
    foreach ($users as $u) {
        $r[] = [
            e($u['login']),
            e($u['name']),
            e(ROLES[$u['role']]),
            $u['admin'] ? 'Yes' : '—',
            $u['enabled'] ? 'Enabled' : 'Disabled',
        ];
    }
    $body = section('School accounts', table(['Login', 'Person', 'Role', 'Administration', 'Status'], $r));
    $body .= fold(
        'Create an account',
        form(
            'account',
            grid(
                field('Username', 'login'),
                field('Initial password · 12–72 bytes', 'password', '', 'password'),
                selectBox('Person', 'person_id', $people),
                selectBox('Role', 'role', ROLES),
            ) . checkBox('Allow account and school administration for this ICT account', 'admin'),
            'Create account',
        ),
    );
    $body .= fold(
        'Manage an account',
        form(
            'manage',
            grid(
                selectBox('Account', 'user_id', $accounts),
                selectBox(
                    'Operation',
                    'operation',
                    opt([
                        'Enable',
                        'Disable',
                        'Reset password',
                        'Grant administration',
                        'Remove administration',
                    ]),
                ),
                field('New password for reset', 'password', '', 'password', false),
            ),
            'Save account change',
        ),
    );
    $body .= fold(
        'People and locations',
        form('person', field('Person name', 'name'), 'Add person') .
            form(
                'room',
                field('Location name', 'name') . checkBox('This is a laboratory', 'laboratory'),
                'Add location',
            ) .
            form(
                'rename',
                selectBox('Person', 'id', $people) . field('Corrected name', 'name'),
                'Rename person',
                ['entity' => 'people'],
            ) .
            form(
                'rename',
                selectBox('Location', 'id', $locs) . field('Corrected name', 'name'),
                'Rename location',
                ['entity' => 'locations'],
            ),
    );
    $labs = array_column(rows('SELECT id,name FROM locations WHERE laboratory=1 ORDER BY name'), 'name', 'id');
    $grants = [];
    foreach (
        rows(
            'SELECT u.login,l.name FROM lab_access x JOIN users u ON u.id=x.user_id JOIN locations l ON l.id=x.location_id ORDER BY l.name,u.login',
        )
        as $g
    ) {
        $grants[] = [e($g['login']), e($g['name'])];
    }
    $body .= fold(
        'Laboratory access',
        table(['Faculty account', 'Authorized laboratory'], $grants) .
            form(
                'lab_access',
                grid(
                    selectBox('Faculty account', 'user_id', $faculty),
                    selectBox('Laboratory', 'location_id', $labs),
                    selectBox('Operation', 'operation', opt(['Grant', 'Revoke'])),
                ),
                'Update lab access',
            ),
    );
    $audit = [];
    foreach (
        rows(
            'SELECT e.*,p.name FROM events e JOIN users u ON u.id=e.actor JOIN people p ON p.id=u.person_id ORDER BY e.id DESC LIMIT 100',
        )
        as $r
    ) {
        $audit[] = [e($r['occurred']), e($r['name']), e($r['kind']), e($r['detail'])];
    }
    page(
        'Administration',
        $body . $settingsForm . fold('Recent audit entries', table(['Recorded', 'Staff', 'Action', 'Record'], $audit)),
        'settings',
    );
}
