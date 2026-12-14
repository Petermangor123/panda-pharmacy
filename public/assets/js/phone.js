(function () {
    var hint = 'Enter a phone number, or leave this blank.';

    function normalize(value) {
        var trimmed = String(value || '').trim();
        if (trimmed === '') {
            return '';
        }
        var compact = trimmed.replace(/[\s().-]/g, '');
        if (compact.indexOf('00') === 0) {
            compact = '+' + compact.slice(2);
        }
        if (/^\+[1-9]\d{7,14}$/.test(compact) || /^[0-9]{6,15}$/.test(compact)) {
            return compact;
        }
        return null;
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        var fields = form.querySelectorAll('[data-international-phone]');
        var blocked = false;
        fields.forEach(function (field) {
            var existing = field.parentElement ? field.parentElement.querySelector('.phone-client-error') : null;
            if (existing) {
                existing.remove();
            }
            field.setCustomValidity('');
            if (normalize(field.value) !== null) {
                return;
            }
            blocked = true;
            var fieldHint = hint;
            var message = document.createElement('div');
            message.className = 'invalid-feedback d-block phone-client-error';
            message.textContent = fieldHint;
            field.insertAdjacentElement('afterend', message);
        });
        if (blocked) {
            event.preventDefault();
        }
    });
})();
