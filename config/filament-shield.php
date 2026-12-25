<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Filament\Pages\Dashboard;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;

return [
    'shield_resource' => [
        'slug' => 'roles',
        'show_model_path' => true,
        'cluster' => null,
        'tabs' => [
            'pages' => true,
            'widgets' => true,
            'resources' => true,
            'custom_permissions' => true,
        ],
    ],

    'tenant_model' => null,

    'auth_provider_model' => 'App\\Models\\User',

    'super_admin' => [
        'enabled' => true,
        'name' => 'admin',
        'define_via_gate' => false,
        'intercept_gate' => 'before',
    ],

    'panel_user' => [
        'enabled' => true,
        'name' => 'panel_user',
    ],

    'permissions' => [
        'separator' => ':',
        'case' => 'pascal',
        'generate' => true,
        // CMS permissions keep their snake_case names (see custom_permissions).
        'format_custom_permission_keys' => false,
    ],

    'policies' => [
        'path' => app_path('Policies'),
        'merge' => true,
        'generate' => true,
        'methods' => [
            'viewAny', 'view', 'create', 'update', 'delete', 'deleteAny', 'restore',
            'forceDelete', 'forceDeleteAny', 'restoreAny', 'replicate', 'reorder',
        ],
        'single_parameter_methods' => [
            'viewAny',
            'create',
            'deleteAny',
            'forceDeleteAny',
            'restoreAny',
            'reorder',
        ],
    ],

    'localization' => [
        'enabled' => false,
        'key' => 'filament-shield::filament-shield.resource_permission_prefixes_labels',
    ],

    'resources' => [
        'subject' => 'model',
        'manage' => [
            RoleResource::class => [
                'viewAny',
                'view',
                'create',
                'update',
                'delete',
            ],
        ],
        'exclude' => [
            //
        ],
    ],

    'pages' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            Dashboard::class,
        ],
    ],

    'widgets' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            AccountWidget::class,
            FilamentInfoWidget::class,
        ],
    ],

    // Permissions the CMS checks directly, shown on the role form's
    // "Custom permissions" tab (created by the CMS role migrations).
    'custom_permissions' => [
        'view_any_page' => 'View pages',
        'create_page' => 'Create pages',
        'update_page' => 'Edit pages',
        'delete_page' => 'Delete pages',
        'restore_page' => 'Restore pages',
        'review_page' => 'Review pages',
        'publish_page' => 'Publish pages',
        'view_any_post' => 'View posts',
        'create_post' => 'Create posts',
        'update_post' => 'Edit own posts',
        'update_any_post' => 'Edit anyone\'s posts',
        'delete_post' => 'Delete posts',
        'restore_post' => 'Restore posts',
        'review_post' => 'Review posts',
        'publish_post' => 'Publish posts',
        'view_any_media' => 'View media',
        'create_media' => 'Upload media',
        'update_media' => 'Edit media',
        'delete_media' => 'Delete media',
        'manage_taxonomy' => 'Manage categories and tags',
        'view_audit_log' => 'View the activity log',
        'manage_design' => 'Manage the website design',
        'manage_redirects' => 'Manage redirects',
        'manage_forms' => 'Manage forms and submissions',
        'manage_sections' => 'Manage reusable sections',
        'send_newsletters' => 'Write newsletters and send them to every subscriber',
        'moderate_comments' => 'Moderate comments',
        'view_any_entry' => 'View collection entries',
        'create_entry' => 'Create entries',
        'update_entry' => 'Edit entries',
        'delete_entry' => 'Delete entries',
        'restore_entry' => 'Restore entries',
        'review_entry' => 'Review entries',
        'publish_entry' => 'Publish entries',
        'manage_collections' => 'Define collections and their fields',
        'view_any_record' => 'View every app record',
        'create_record' => 'Create app records',
        'update_record' => 'Edit app records and move their status',
        'delete_record' => 'Delete app records',
        'export_records' => 'Export app records and members\' app data',
        'manage_app_roles' => 'Manage app roles and who has them',
        'manage_automations' => 'Decide what the app does by itself',
    ],

    'discovery' => [
        'discover_all_resources' => false,
        'discover_all_widgets' => false,
        'discover_all_pages' => false,
    ],

    'register_role_policy' => true,
];
