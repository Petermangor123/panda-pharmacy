document.querySelectorAll('form[data-confirm-cancel]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
        var message = form.getAttribute('data-confirm-cancel') || 'Cancel this order?';
        if (!window.confirm(message)) {
            event.preventDefault();
        }
    });
});
