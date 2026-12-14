(function () {
    var root = document.body;
    if (!root.classList.contains("desk")) {
        return;
    }

    var storageKey = "panda-desk-collapsed";
    var toggle = document.querySelector("[data-desk-toggle]");
    var backdrop = document.querySelector("[data-desk-backdrop]");
    var wide = window.matchMedia("(min-width: 992px)");

    function setExpanded() {
        if (!toggle) {
            return;
        }
        var open = wide.matches ? !root.classList.contains("is-collapsed") : root.classList.contains("is-open");
        toggle.setAttribute("aria-expanded", open ? "true" : "false");
    }

    if (wide.matches && window.localStorage.getItem(storageKey) === "1") {
        root.classList.add("is-collapsed");
    }
    setExpanded();

    if (toggle) {
        toggle.addEventListener("click", function () {
            if (wide.matches) {
                root.classList.toggle("is-collapsed");
                window.localStorage.setItem(storageKey, root.classList.contains("is-collapsed") ? "1" : "0");
            } else {
                root.classList.toggle("is-open");
            }
            setExpanded();
        });
    }

    if (backdrop) {
        backdrop.addEventListener("click", function () {
            root.classList.remove("is-open");
            setExpanded();
        });
    }

    document.addEventListener("keydown", function (event) {
        if (event.key === "Escape") {
            root.classList.remove("is-open");
            setExpanded();
        }
    });

    document.querySelectorAll(".med-actions [data-bs-toggle='dropdown']").forEach(function (button) {
        var parent = button.parentElement;
        var menu = parent.querySelector(".dropdown-menu");
        if (!menu) {
            return;
        }

        function placeMenu() {
            var rect = button.getBoundingClientRect();
            var height = menu.offsetHeight;
            var width = menu.offsetWidth;
            var gap = 6;
            var spaceBelow = window.innerHeight - rect.bottom;
            var spaceAbove = rect.top;
            var openUp = spaceBelow < height + 12 && spaceAbove > spaceBelow;
            var top = openUp ? rect.top - height - gap : rect.bottom + gap;
            var left = rect.right - width;
            var limit = Math.max(8, window.innerWidth - width - 8);
            if (left < 8) {
                left = 8;
            }
            if (left > limit) {
                left = limit;
            }
            if (top < 8) {
                top = 8;
            }
            if (top + height > window.innerHeight - 8) {
                top = Math.max(8, window.innerHeight - height - 8);
            }
            parent.classList.toggle("show-up", openUp);
            menu.style.position = "fixed";
            menu.style.right = "auto";
            menu.style.bottom = "auto";
            menu.style.margin = "0";
            var box = menu.getBoundingClientRect();
            left = rect.right - box.width;
            limit = Math.max(8, window.innerWidth - box.width - 8);
            if (left < 8) {
                left = 8;
            }
            if (left > limit) {
                left = limit;
            }
            menu.style.top = Math.round(top) + "px";
            menu.style.left = Math.round(left) + "px";
        }

        function clearMenu() {
            menu.style.position = "";
            menu.style.top = "";
            menu.style.left = "";
            menu.style.right = "";
            menu.style.bottom = "";
            menu.style.margin = "";
            parent.classList.remove("show-up");
        }

        button.addEventListener("shown.bs.dropdown", function () {
            placeMenu();
            requestAnimationFrame(placeMenu);
            var scroller = button.closest(".table-responsive");
            function update() {
                if (button.getAttribute("aria-expanded") === "true") {
                    placeMenu();
                }
            }
            window.addEventListener("scroll", update, true);
            window.addEventListener("resize", update);
            if (scroller) {
                scroller.addEventListener("scroll", update);
            }
            button.addEventListener("hidden.bs.dropdown", function () {
                window.removeEventListener("scroll", update, true);
                window.removeEventListener("resize", update);
                if (scroller) {
                    scroller.removeEventListener("scroll", update);
                }
                clearMenu();
            }, { once: true });
        });
    });
}());
