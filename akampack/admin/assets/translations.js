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
})();
