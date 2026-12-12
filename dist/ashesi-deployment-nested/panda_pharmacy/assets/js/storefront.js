(function () {
    var drawer = document.getElementById('cart-drawer');

    function setOpen(open) {
        if (!drawer) {
            return;
        }
        drawer.hidden = !open;
        document.body.classList.toggle('cart-open', open);
    }

    document.addEventListener('click', function (event) {
        var toggle = event.target.closest('[data-password-toggle]');
        if (toggle) {
            var field = document.getElementById(toggle.getAttribute('data-password-toggle'));
            if (!field) {
                return;
            }
            var showing = field.type === 'text';
            field.type = showing ? 'password' : 'text';
            toggle.textContent = showing ? 'Show' : 'Hide';
            toggle.setAttribute('aria-pressed', showing ? 'false' : 'true');
            return;
        }

        if (!drawer) {
            return;
        }
        if (event.target.closest('[data-cart-open]')) {
            event.preventDefault();
            setOpen(true);
            return;
        }
        if (event.target.closest('[data-cart-close]')) {
            setOpen(false);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            setOpen(false);
        }
    });

    if (drawer && new URLSearchParams(window.location.search).get('open_cart') === '1') {
        setOpen(true);
    }
})();
