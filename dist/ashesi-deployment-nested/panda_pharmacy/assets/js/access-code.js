document.querySelectorAll('[data-copy-access]').forEach(function (button) {
    button.addEventListener('click', function () {
        var source = document.getElementById(button.getAttribute('data-copy-access') || '');
        var notice = document.getElementById('access-code-copied');
        var code = source ? source.textContent.trim() : '';
        if (code === '') {
            return;
        }
        var done = function () {
            if (notice) {
                notice.hidden = false;
            }
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(code).then(done).catch(function () {
                copyManually(code, done);
            });
            return;
        }
        copyManually(code, done);
    });
});

function copyManually(code, done) {
    var field = document.createElement('textarea');
    field.value = code;
    field.setAttribute('readonly', '');
    field.style.position = 'fixed';
    field.style.left = '-9999px';
    document.body.appendChild(field);
    field.select();
    var copied = false;
    try {
        copied = document.execCommand('copy');
    } catch (error) {
        copied = false;
    }
    field.remove();
    if (copied) {
        done();
    }
}
