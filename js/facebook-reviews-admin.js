(function () {
    "use strict";
    document.querySelectorAll("[data-confirm-delete]").forEach(function (form) {
        form.addEventListener("submit", function (event) {
            if (!window.confirm("Delete this recommendation permanently?")) {
                event.preventDefault();
            }
        });
    });
}());
