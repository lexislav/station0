<?php

use Delight\Auth\Role;

// Hierarchy (admin ⊃ chief-editor ⊃ editor ⊃ contributor) and what each may do:
// Station0\Support\Roles.
return [
    'admin' => Role::ADMIN,
    // Chief editor: everything an editor may, plus the editorial accounts,
    // the search log and every kind of redirect rule.
    'chief-editor' => Role::SUPER_EDITOR,
    'editor' => Role::EDITOR,
    // Contributor (0.52): writes own drafts and submits them for review;
    // an editor or above publishes or returns them.
    'contributor' => Role::CONTRIBUTOR,
    // Public-site accounts (members-only access) — no admin access, see `admin.roles`.
    'member' => Role::SUBSCRIBER,
];
