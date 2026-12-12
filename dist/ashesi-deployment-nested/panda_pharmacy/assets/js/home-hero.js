(function () {
    var root = document.querySelector('[data-home-hero]');
    if (!root) {
        return;
    }

    var stage = root.querySelector('[data-hero-stage]');
    var slides = Array.prototype.slice.call(root.querySelectorAll('[data-hero-slide]'));
    var dots = Array.prototype.slice.call(root.querySelectorAll('[data-hero-dot]'));
    var index = 0;
    var timer = 0;
    var paused = false;
    var tracking = false;
    var startX = 0;
    var startY = 0;
    var interval = 5500;
    var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function measure() {
        var tallest = 0;
        slides.forEach(function (slide) {
            tallest = Math.max(tallest, slide.offsetHeight);
        });
        if (tallest > 0) {
            stage.style.height = tallest + 'px';
        }
    }

    function show(next) {
        if (!slides.length) {
            return;
        }
        index = (next + slides.length) % slides.length;
        slides.forEach(function (slide, slideIndex) {
            var active = slideIndex === index;
            slide.classList.toggle('is-active', active);
            slide.setAttribute('aria-hidden', active ? 'false' : 'true');
            if (active) {
                slide.removeAttribute('inert');
            } else {
                slide.setAttribute('inert', '');
            }
        });
        dots.forEach(function (dot, dotIndex) {
            var active = dotIndex === index;
            dot.classList.toggle('is-active', active);
            dot.setAttribute('aria-current', active ? 'true' : 'false');
        });
        measure();
    }

    function stop() {
        window.clearInterval(timer);
        timer = 0;
    }

    function play() {
        if (paused || reduceMotion || slides.length < 2) {
            stop();
            return;
        }
        stop();
        timer = window.setInterval(function () {
            show(index + 1);
        }, interval);
    }

    root.addEventListener('click', function (event) {
        if (event.target.closest('[data-hero-prev]')) {
            show(index - 1);
            play();
            return;
        }
        if (event.target.closest('[data-hero-next]')) {
            show(index + 1);
            play();
            return;
        }
        var dot = event.target.closest('[data-hero-dot]');
        if (!dot) {
            return;
        }
        show(Number(dot.getAttribute('data-hero-dot')));
        play();
    });

    root.addEventListener('mouseenter', function () {
        paused = true;
        stop();
    });

    root.addEventListener('mouseleave', function () {
        paused = false;
        play();
    });

    root.addEventListener('focusin', function () {
        paused = true;
        stop();
    });

    root.addEventListener('focusout', function (event) {
        if (!root.contains(event.relatedTarget)) {
            paused = false;
            play();
        }
    });

    root.addEventListener('keydown', function (event) {
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
            return;
        }
        if (event.target.closest('a, input, textarea, select')) {
            return;
        }
        event.preventDefault();
        show(event.key === 'ArrowLeft' ? index - 1 : index + 1);
        play();
    });

    stage.addEventListener('pointerdown', function (event) {
        if (event.pointerType === 'mouse' && event.button !== 0) {
            return;
        }
        if (event.target.closest('a, button')) {
            return;
        }
        tracking = true;
        paused = true;
        stop();
        startX = event.clientX;
        startY = event.clientY;
    });

    stage.addEventListener('pointerup', function (event) {
        if (!tracking) {
            return;
        }
        tracking = false;
        var dx = event.clientX - startX;
        var dy = event.clientY - startY;
        if (Math.abs(dx) >= 40 && Math.abs(dx) > Math.abs(dy)) {
            show(dx < 0 ? index + 1 : index - 1);
        }
        paused = false;
        play();
    });

    stage.addEventListener('pointercancel', function () {
        tracking = false;
        paused = false;
        play();
    });

    window.addEventListener('resize', measure);
    stage.classList.add('is-ready');
    show(0);
    play();
}());
