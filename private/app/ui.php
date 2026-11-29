<?php
function linkTo(string $label, string $page, array $args = [], string $class = ''): string
{
    return '<a class="' . e($class) . '" href="' . e(url($page, $args)) . '">' . e($label) . '</a>';
}
function hide(string $name, mixed $value): string
{
    return '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '">';
}
function form(string $action, string $inner, string $button, array $hidden = [], bool $fetch = true): string
{
    $h = hide('action', $action) . hide('csrf', $_SESSION['csrf']) . hide('nonce', bin2hex(random_bytes(16)));
    foreach ($hidden as $k => $v) {
        $h .= hide($k, $v);
    }
    return '<form method="post" action="?" ' .
        ($fetch ? 'data-submit' : '') .
        ' class="entry">' .
        $h .
        $inner .
        '<p class="form-error" role="alert" hidden></p><div class="submit"><button>' .
        e($button) .
        '</button></div></form>';
}
function field(
    string $label,
    string $key,
    string $value = '',
    string $type = 'text',
    bool $required = true,
    string $extra = '',
): string {
    return '<label>' .
        e($label) .
        '<input name="' .
        e($key) .
        '" type="' .
        e($type) .
        '" value="' .
        e($value) .
        '" ' .
        ($required ? 'required ' : '') .
        $extra .
        '></label>';
}
function area(string $label, string $key, string $value = '', bool $required = true): string
{
    return '<label>' .
        e($label) .
        '<textarea name="' .
        e($key) .
        '" rows="3" ' .
        ($required ? 'required' : '') .
        '>' .
        e($value) .
        '</textarea></label>';
}
function selectBox(
    string $label,
    string $key,
    array $options,
    mixed $selected = null,
    string $extra = '',
): string {
    $o = '';
    foreach ($options as $v => $t) {
        $o .=
            '<option value="' .
            e($v) .
            '" ' .
            ((string) $v === (string) $selected ? 'selected' : '') .
            '>' .
            e($t) .
            '</option>';
    }
    return '<label>' . e($label) . '<select name="' . e($key) . '" ' . $extra . '>' . $o . '</select></label>';
}
function opt(array $list): array
{
    return array_combine($list, $list);
}
function directory(string $table): array
{
    return array_column(rows("SELECT id,name FROM $table ORDER BY name"), 'name', 'id');
}
function checkBox(string $label, string $key, string $value = '1', bool $required = false): string
{
    return '<label class="check"><input type="checkbox" name="' .
        e($key) .
        '" value="' .
        e($value) .
        '" ' .
        ($required ? 'required' : '') .
        '>' .
        e($label) .
        '</label>';
}
function grid(string ...$items): string
{
    return '<div class="grid">' . implode('', $items) . '</div>';
}
function note(string $s): string
{
    return '<p class="note">' . e($s) . '</p>';
}
function section(string $title, string $body): string
{
    return '<section class="panel"><h2>' . e($title) . '</h2>' . $body . '</section>';
}
function fold(string $title, string $body, string $id = ''): string
{
    return '<details class="panel"' . ($id ? ' id="' . e($id) . '"' : '') . '><summary>' . e($title) . '</summary>' . $body . '</details>';
}
function table(array $headers, array $body, string $empty = 'No records yet.'): string
{
    if (!$body) {
        return '<p class="empty">' . e($empty) . '</p>';
    }
    $thead = '';
    foreach ($headers as $h) {
        $thead .= '<th scope="col">' . e($h) . '</th>';
    }
    $trs = '';
    foreach ($body as $row) {
        $trs .= '<tr><td>' . implode('</td><td>', $row) . '</td></tr>';
    }
    return '<div class="table-wrap"><table><thead><tr>' .
        $thead .
        '</tr></thead><tbody>' .
        $trs .
        '</tbody></table></div>';
}
function searchableList(string $label, string $contents): string
{
    if (!str_contains($contents, '<table>')) {
        return $contents;
    }
    return '<div data-search-list><div hidden class="list-search no-print">' .
        field($label, 'list_search', '', 'search', false) .
        '</div>' . $contents . '<p hidden data-empty-search>No matching records.</p></div>';
}
function chip(string $s): string
{
    $c = match ($s) {
        'Serviceable', 'Matched', 'Closed', 'Resolved' => 'good',
        'For Repair', 'Mismatch', 'In Progress', 'Expiring' => 'warn',
        'Missing', 'Condemned', 'Expired' => 'bad',
        default => 'neutral',
    };
    return '<span class="chip ' . $c . '">' . e($s) . '</span>';
}
function pairs(array $values): string
{
    $h = '<dl class="pairs">';
    foreach ($values as $l => $v) {
        $h .= '<div><dt>' . e($l) . '</dt><dd>' . e($v ?? 'Unknown') . '</dd></div>';
    }
    return $h . '</dl>';
}
function navItem(string $label, string $dest, string $current): string
{
    return linkTo($label, $dest, [], $dest === $current ? 'current' : '');
}
function page(string $title, string $body, string $route = '', string $description = ''): void
{
    $u = isset($_SESSION['uid']) ? user() : null;
    $s = settings();
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' .
        e($title) .
        ' · DTech</title><link rel="icon" href="dtech-logo.png"><link rel="stylesheet" href="style.css"><script defer src="qr.js"></script><script defer src="app.js"></script></head><body>';
    if (!$u) {
        echo $body . '</body></html>';
        return;
    }
    $home = $u['role'] === 'Faculty' ? 'My Equipment' : 'Overview';
    $links = navItem($home, 'home', $route);
    if ($u['role'] !== 'Faculty') {
        $links .=
            navItem('Equipment register', 'register', $route) . navItem('Deliveries', 'deliveries', $route);
    }
    $links .= navItem('Fault tickets', 'tickets', $route);
    if ($u['role'] !== 'Faculty') {
        $links .= navItem('Maintenance log', 'maintenance', $route) .
            navItem('Documents', 'documents', $route) . navItem('Physical counts', 'counts', $route) .
            navItem('Inventory report', 'inventory', $route);
    }
    if ($u['role'] === 'Property') {
        $links .= navItem('Handovers', 'handover', $route);
    }
    if ($u['admin'] && $u['role'] === 'ICT') {
        $links .= navItem('Administration', 'settings', $route);
    }
    $parents = ['register' => 'Equipment register', 'deliveries' => 'Deliveries', 'handover' => 'Handovers',
        'documents' => 'Documents', 'counts' => 'Physical counts', 'tickets' => 'Fault tickets', 'home' => $home];
    $back = isset($parents[$route]) && ($_GET['p'] ?? 'home') !== $route
        ? '<div class="back-link no-print">'.linkTo('Back to '.$parents[$route], $route).'</div>' : '';
    echo '<a href="#main" class="skip">Skip to content</a><header><a class="brand-link" href="?" aria-label="DTech workspace"><img src="dtech-logo.png" alt="DTech"></a><span class="product">DCP Inventory</span><span class="school">' .
        e($s['school']) .
        '</span></header><div class="shell"><aside><nav aria-label="Workspace">' .
        $links .
        '</nav><div class="account"><b>' .
        e($u['name']) .
        '</b><small>' .
        e(ROLES[$u['role']]) .
        '</small>' .
        linkTo('Change password', 'password', [], $route === 'password' ? 'current' : '') .
        form('logout', '', 'Sign out') .
        '</div></aside><main id="main">' . $back . '<div class="heading"><h1>' .
        e($title) .
        '</h1>' .
        ($description ? note($description) : '') .
        '</div>' .
        $body .
        '</main></div></body></html>';
}
function loginView(string $error = ''): void
{
    $s = settings();
    $left =
        '<div class="brand-page"><img class="brand-emblem" src="dtech-logo.png" alt="DTech"><div class="brand-title"><h1>DCP Package <br>Inventory &amp; <br>Tracking System</h1><div class="brand-rule"></div></div><p>' .
        e($s['school']) .
        '</p></div>';
    $fields =
        field('Username', 'login', '', 'text', true, 'autocomplete="username" autofocus') .
        field('Password', 'password', '', 'password', true, 'autocomplete="current-password"');
    page(
        'Sign in',
        '<main class="login">' .
            $left .
            '<section class="sign-in"><div><h2>Staff sign-in</h2>' .
            ($error ? '<p role="alert" class="form-error">' . e($error) . '</p>' : '') .
            form('login', $fields, 'Sign in', [], false) .
            '</div></section></main>',
    );
}
function printButton(string $label = 'Print'): string
{
    return '<button type="button" class="print-trigger no-print">' . e($label) . '</button>';
}
function unitLink(array $a): string
{
    return linkTo($a['code'], 'asset', ['id' => $a['id']], 'asset-id');
}
function unitTable(array $units, bool $faculty = false): string
{
    $body = [];
    foreach ($units as $a) {
        $r = [
            unitLink($a) . '<small>' . e($a['serial'] ?? 'Serial unrecorded') . '</small>',
            e($a['model']) . '<small>' . e($a['batch']) . '</small>',
            e($a['room']) . '<small>' . e($a['holder'] ?? 'Unassigned') . '</small>',
            chip($a['state']),
        ];
        if ($faculty) {
            $r[] = linkTo('Report a fault', 'fault', ['id' => $a['id']]);
        }
        $body[] = $r;
    }
    $heads = ['Asset / serial', 'Equipment / batch', 'Location / person', 'Condition'];
    if ($faculty) {
        $heads[] = 'Action';
    }
    return table($heads, $body, 'No equipment matches this view.');
}
