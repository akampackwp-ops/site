</div>
</div>
<script>
(() => {
    const shell = document.querySelector('.admin-layout');
    if (!shell) return;
    if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
    const resetAdminScroll = () => {
        shell.scrollTop = 0;
        shell.scrollLeft = 0;
    };
    resetAdminScroll();
    window.addEventListener('pageshow', resetAdminScroll);
})();
</script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/form-controls.js')) ?>" defer></script>
