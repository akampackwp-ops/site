<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$contentEditor = file_get_contents($root . '/admin/content-edit.php');
$menuEditor = file_get_contents($root . '/admin/menus.php');
$footerEditor = file_get_contents($root . '/admin/footer.php');
$sharedStyles = file_get_contents($root . '/admin/assets/editor-workspace.css');
$pageBuilderStyles = file_get_contents($root . '/admin/assets/page-builder-workspace.css');
$featuredPicker = file_get_contents($root . '/admin/assets/featured-image.js');
$articleEditorScript = file_get_contents($root . '/admin/assets/article-editor.js');
$articleEditorCss = file_get_contents($root . '/admin/assets/article-editor.css');
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Editor workbar test failed: ' . $message);
    }
};
$assert(str_contains($contentEditor, 'class="page-workbar"') && str_contains($contentEditor, 'class="page-workbar article-workbar"'), 'page and article editors share the same top workbar structure');
$assert(str_contains($contentEditor, 'id="page-title-input"') && str_contains($contentEditor, 'data-page-slug') && str_contains($contentEditor, 'page-seo-popover'), 'article workbar includes title, editable address and SEO tools');
$assert(str_contains($contentEditor, 'article-publish-actions') && str_contains($contentEditor, 'name="target_status" value="draft"') && str_contains($contentEditor, 'name="target_status" value="published"'), 'article workbar exposes draft and publish actions');
$assert(str_contains($contentEditor, 'data-rich-editor') && str_contains($contentEditor, 'data-html-source') && str_contains($contentEditor, 'data-mode-code') && str_contains($contentEditor, 'data-rich-format') && str_contains($contentEditor, 'data-rich-color') && str_contains($contentEditor, 'data-rich-image') && str_contains($contentEditor, 'article-editor.js?rev=article-mode-switch-12-20261222'), 'article uses a dedicated rich text editor with heading, formatting and text color controls');
$assert(str_contains($articleEditorScript, 'documentData.sections=[{type:\'html\',html:currentHtml()}]') && str_contains($articleEditorScript, 'media-picker.php') && str_contains($articleEditorScript, 'inserted.src=src') && str_contains($articleEditorScript, 'source.dispatchEvent(new Event(\'input\'') && str_contains($articleEditorCss, '.article-rich-canvas'), 'article editor serializes rich HTML into the supported private content schema');
$articleBranchStart = strpos($contentEditor, '<div class="article-editor-toolbar"');
$articleBranchEnd = $articleBranchStart === false ? false : strpos($contentEditor, '</form>', $articleBranchStart);
$articleBranch = $articleBranchStart === false || $articleBranchEnd === false ? '' : substr($contentEditor, $articleBranchStart, $articleBranchEnd - $articleBranchStart);
$assert($articleBranch !== '' && !str_contains($articleBranch, 'data-content-builder') && !str_contains($articleBranch, 'builder.js') && !str_contains($articleBranch, 'visual-preview.js'), 'article editor markup and scripts stay outside the page builder');
$assert(str_contains($contentEditor, 'featured-image.js') && str_contains($featuredPicker, 'media-picker.php') && str_contains($featuredPicker, 'featured_image'), 'article featured image control has a working media-library integration');
$assert(str_contains($menuEditor, 'class="page-workbar editor-workbar menu-topbar"') && str_contains($menuEditor, 'data-content-builder') && str_contains($menuEditor, 'data-builder-raw-html') && str_contains($menuEditor, 'builder.js'), 'menu editor uses the shared section builder and common top workbar');
$assert(str_contains($footerEditor, 'class="page-workbar editor-workbar"') && str_contains($footerEditor, 'data-content-builder') && str_contains($footerEditor, 'data-preview-tail') && str_contains($footerEditor, 'builder.js'), 'footer editor uses the shared section builder and common top workbar');
$assert(str_contains($contentEditor, 'editor-workspace.css') && str_contains($menuEditor, 'editor-workspace.css') && str_contains($footerEditor, 'editor-workspace.css') && str_contains($sharedStyles, '.page-workbar') && str_contains($sharedStyles, '.page-workbar-tools'), 'all editor workbars share the same responsive styling');
$assert(str_contains($sharedStyles, 'One consistent workbar frame across page, article, menu and footer editors.') && str_contains($sharedStyles, 'max-width:1490px') && str_contains($sharedStyles, 'min-height:82px') && str_contains($sharedStyles, 'body:is(.page-editor,.article-editor,.menu-builder-page,.footer-builder-page) .page-workbar'), 'all four editors use the same centered responsive workbar frame');
$assert(str_contains($contentEditor, 'editor-workspace.css?v=workspace-date-control-10-20261224') && str_contains($menuEditor, 'editor-workspace.css?v=workspace-9-20261223') && str_contains($footerEditor, 'editor-workspace.css?v=workspace-9-20261223'), 'all four editor routes request the current shared workbar stylesheet cache');
$pageBuilderCssConditional = str_contains($contentEditor, "<?php if (\$item['content_type'] === 'page'): ?>")
    && str_contains($contentEditor, "page-builder-workspace.css?v=page-builder-workspace-1-20261221")
    && str_contains($contentEditor, "<?php endif; ?>");
$assert($pageBuilderCssConditional && str_contains($pageBuilderStyles, '.builder') && str_contains($pageBuilderStyles, '.builder-section'), 'section builder styling is isolated in a page-only stylesheet');
$assert(str_contains($pageBuilderStyles, 'body.page-editor .builder') && !str_contains($pageBuilderStyles, '.article-editor'), 'page-only builder workspace rules do not target the independent article editor');
$pageBuilderAssetStart = strpos($contentEditor, "<?php if (\$item['content_type'] === 'page'): ?>", strpos($contentEditor, 'page-editor.css?v=editor-close-position-3-20261226'));
$pageBuilderAssetMarker = $pageBuilderAssetStart === false ? false : strpos($contentEditor, 'builder.css?v=builder-status-hidden-1-20261226', $pageBuilderAssetStart);
$pageBuilderAssetEnd = $pageBuilderAssetMarker === false ? false : strpos($contentEditor, '<?php endif; ?>', $pageBuilderAssetMarker);
$pageBuilderAssetCode = $pageBuilderAssetMarker !== false && $pageBuilderAssetEnd !== false
    ? substr($contentEditor, $pageBuilderAssetStart, $pageBuilderAssetEnd - $pageBuilderAssetStart)
    : '';
$pageBuilderAssetBranch = str_contains($pageBuilderAssetCode, 'builder.css?v=builder-status-hidden-1-20261226')
    && str_contains($pageBuilderAssetCode, 'page-builder-workspace.css?v=page-builder-workspace-1-20261221')
    && str_contains($pageBuilderAssetCode, 'content-renderer.css');
$pageBuilderScriptBranch = (bool) preg_match('/<section class="builder"[\\s\\S]*?builder\\.js\\?v=toolbar-remove-raised-1-20261226[\\s\\S]*?<\\?php else: \\?>/', $contentEditor);
$assert($pageBuilderAssetBranch && $pageBuilderScriptBranch, 'all page builder CSS and JavaScript assets stay inside the page-only branch');
$assert(str_contains($contentEditor, 'page-editor.css?v=editor-close-position-3-20261226') && str_contains($contentEditor, 'article-editor.css?rev=article-rich-10-20261222'), 'page and article editor stylesheets are both explicitly loaded');
$articleCssBranchStart = strpos($contentEditor, '<?php if ($item[\'content_type\'] === \'article\'): ?>');
$articleCssBranchEnd = $articleCssBranchStart === false ? false : strpos($contentEditor, '<?php endif; ?>', $articleCssBranchStart);
$articleCssBranch = $articleCssBranchStart !== false && $articleCssBranchEnd !== false
    && str_contains(substr($contentEditor, $articleCssBranchStart, $articleCssBranchEnd - $articleCssBranchStart), 'article-editor.css?rev=article-rich-10-20261222');
$assert($articleCssBranch && str_contains($articleEditorCss, '.article-rich-canvas') && !str_contains($articleEditorCss, '.builder') && !str_contains($articleEditorCss, '.page-editor'), 'article rich editor styling is conditionally loaded and contains no page-builder selectors');
$articleScriptBranch = (bool) preg_match('/<\?php else: \?>[\s\S]*?article-editor\.js\?rev=article-mode-switch-12-20261222[\s\S]*?<\?php endif; \?>/', $contentEditor);
$assert($articleScriptBranch && !str_contains($articleBranch, 'page-builder-workspace.css') && !str_contains($articleBranch, 'content-renderer.css'), 'article branch does not load page-only builder or structured-content renderer styles');
$assert(str_contains($contentEditor, "if (\$item['content_type'] === 'page')") && str_contains($contentEditor, 'builder.js?v=toolbar-remove-raised-1-20261226') && str_contains($contentEditor, 'visual-preview.js?v=shared-preview-21'), 'page builder scripts are loaded only in the page branch');
$assert(str_contains($articleEditorScript, 'const isAllowedLinkUrl=value=>') && str_contains($articleEditorScript, "if(value.startsWith('//'))return false;") && str_contains($articleEditorScript, "parsed.protocol==='https:'") && str_contains($articleEditorScript, "!parsed.username&&!parsed.password"), 'article rich editor rejects protocol-relative links and credential-bearing HTTPS URLs before inserting links');
$assert(str_contains($articleEditorScript, "name==='style'") && str_contains($articleEditorScript, "name==='srcset'") && str_contains($articleEditorScript, "name==='href'&&!isAllowedLinkUrl(value)") && str_contains($articleEditorScript, "'script,style,iframe,object,embed,form,input,textarea,select,option,meta,link,svg,video,audio,source,img,base,template,noscript'"), 'article rich editor paste strips active media, inline styles and unsafe link targets');
$assert(str_contains($articleEditorScript, "const allowedTags=new Set(['p','div','span'") && str_contains($articleEditorScript, "node.replaceWith(...node.childNodes)") && str_contains($articleEditorScript, 'base,template,noscript'), 'article paste unwraps unsupported elements and removes base/template containers');
echo 'Editor workbar tests passed: ' . $assertions . " assertions\n";
