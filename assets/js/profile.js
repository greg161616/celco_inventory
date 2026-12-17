'use strict';

(() => {
    const form = document.getElementById('profile-form');
    const dialog = form.closest('dialog');
    const preview = form.querySelector('.profile-preview');
    const names = ['first_name', 'middle_name', 'last_name'].map(key => form.elements[key]);
    function showName() {
        const parts = names.map(field => field.value.trim().replace(/ +/g, ' '));
        preview.querySelector('strong').textContent = parts.filter(Boolean).join(' ') || 'Enter your name above';
        preview.hidden = false;
    }
    form.addEventListener('input', showName);
    showName();
    if (dialog.showModal) {
        const cancel = dialog.querySelector('footer a');
        dialog.removeAttribute('open');
        dialog.showModal();
        // Older browsers may close a newly opened dialog without a cancelable event.
        if (!cancel) {
            dialog.addEventListener('keydown', event => {
                if (event.key === 'Escape') event.preventDefault();
            });
            dialog.addEventListener('close', () => {
                if (!dialog.open && dialog.isConnected) dialog.showModal();
            });
        }
        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            cancel?.click();
        });
    }
    (form.querySelector('[aria-invalid=true]') || [...names, form.elements.birthdate, form.elements.sex].find(field => !field.value) || names[0]).focus();
})();
