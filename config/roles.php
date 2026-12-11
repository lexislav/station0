<?php

use Delight\Auth\Role;

// Hierarchy (admin ⊃ chief-editor ⊃ editor) and what each may do:
// Station0\Support\Roles.
return [
    'admin' => Role::ADMIN,
    // Chief editor: everything an editor may, plus the editorial accounts,
    // the search log and every kind of redirect rule.
    'chief-editor' => Role::SUPER_EDITOR,
    'editor' => Role::EDITOR,
    // Public-site accounts (members-only access) — no admin access, see `admin.roles`.
    'member' => Role::SUBSCRIBER,
];
