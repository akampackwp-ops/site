<?php
declare(strict_types=1);

/** Render a small icon from the shared, code-owned SVG sprite. */
function cms_ui_icon(string $name): string
{
    static $allowed = [
        'layout-dashboard', 'files', 'newspaper', 'image', 'list',
        'users', 'shield-check', 'settings', 'log-out', 'plus',
        'pencil', 'archive', 'search', 'eye', 'menu', 'x', 'trash',
        'rotate-ccw', 'blocks', 'github', 'message-circle', 'pen-tool', 'chart-no-axes-combined', 'share-2',
    ];

    if (!in_array($name, $allowed, true)) {
        return '';
    }

    $source = CMS_BASE_PATH . '/assets/icons.svg#' . $name;
    return '<svg class="icon" aria-hidden="true" focusable="false"><use href="'
        . cms_escape($source) . '"></use></svg>';
}
