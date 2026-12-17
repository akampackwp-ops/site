'use strict';

(() => {
    const dialog = document.querySelector('[data-language-dialog]');
    const openButton = document.querySelector('[data-open-language]');

    if (dialog instanceof HTMLDialogElement && openButton instanceof HTMLButtonElement) {
        openButton.addEventListener('click', () => dialog.showModal());
        document.querySelectorAll('[data-close-language]').forEach((button) => {
            button.addEventListener('click', () => dialog.close());
        });
    }

    document.querySelectorAll('[data-confirm-delete-language]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm('این زبان، تمام ترجمه‌ها، دسته‌ها و فایل‌های خروجی آن به‌طور دائمی حذف می‌شوند. ادامه می‌دهی؟')) {
                event.preventDefault();
            }
        });
    });
})();
