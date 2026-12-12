(function () {
    var root = document.body;
    if (!root.classList.contains("admin-desk")) {
        return;
    }

    var storageKey = "panda-admin-collapsed";
    var toggle = document.querySelector("[data-ad-toggle]");
    var backdrop = document.querySelector("[data-ad-backdrop]");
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
}());
