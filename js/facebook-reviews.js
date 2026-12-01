(function () {
    "use strict";

    var section = document.querySelector("[data-facebook-reviews]");
    if (!section) return;

    var track = section.querySelector("[data-review-track]");
    var status = section.querySelector("[data-review-status]");
    var controls = section.querySelector("[data-review-controls]");
    var previous = section.querySelector("[data-review-prev]");
    var next = section.querySelector("[data-review-next]");
    var pageUrl = "https://www.facebook.com/profile.php?id=100057652381114";
    status.textContent = "Loading recommendations…";

    function safeFacebookUrl(value) {
        try {
            var url = new URL(value || pageUrl, window.location.href);
            if (url.protocol !== "https:" || !(url.hostname === "facebook.com" || url.hostname.endsWith(".facebook.com"))) {
                return pageUrl;
            }
            return url.href;
        } catch (error) {
            return pageUrl;
        }
    }

    function makeElement(tag, className, text) {
        var element = document.createElement(tag);
        if (className) element.className = className;
        if (text) element.textContent = text;
        return element;
    }

    function formatDate(value) {
        var date = new Date(value + "T00:00:00Z");
        if (Number.isNaN(date.getTime())) return "";
        return new Intl.DateTimeFormat(undefined, {
            year: "numeric",
            month: "short",
            day: "numeric",
            timeZone: "UTC"
        }).format(date);
    }

    function renderReview(review, index, total) {
        var card = makeElement("article", "review-card");
        card.setAttribute("role", "group");
        card.setAttribute("aria-roledescription", "slide");
        card.setAttribute("aria-label", (index + 1) + " of " + total);

        var heading = makeElement("div", "review-card-heading");
        heading.appendChild(makeElement("h3", "reviewer-name", review.reviewer_name || "Facebook reviewer"));
        var dateText = formatDate(review.review_date || "");
        if (dateText) {
            var time = makeElement("time", "review-date", dateText);
            time.dateTime = review.review_date;
            heading.appendChild(time);
        }
        card.appendChild(heading);

        var positive = review.recommendation === "positive";
        card.appendChild(makeElement(
            "span",
            "recommendation-badge" + (positive ? "" : " is-negative"),
            positive ? "Recommends Phoenix" : "Does not recommend"
        ));

        var text = (review.review_text || "").trim();
        var quote = makeElement("p", "review-text" + (text ? "" : " is-empty"), text || "Shared a recommendation without written feedback.");
        card.appendChild(quote);

        var footer = makeElement("div", "review-card-footer");
        footer.appendChild(makeElement("span", "review-source-note", "Facebook recommendation"));
        var source = makeElement("a", "review-source", "View source ↗");
        source.href = safeFacebookUrl(review.source_url);
        source.target = "_blank";
        source.rel = "noopener noreferrer";
        footer.appendChild(source);
        card.appendChild(footer);
        return card;
    }

    function stepSize() {
        var card = track.querySelector(".review-card");
        if (!card) return track.clientWidth;
        var styles = window.getComputedStyle(track);
        var gap = parseFloat(styles.columnGap || styles.gap) || 0;
        return card.getBoundingClientRect().width + gap;
    }

    function updateControls() {
        var hasOverflow = track.scrollWidth > track.clientWidth + 2;
        controls.hidden = !hasOverflow;
        previous.disabled = track.scrollLeft <= 2;
        next.disabled = track.scrollLeft + track.clientWidth >= track.scrollWidth - 2;
    }

    previous.addEventListener("click", function () {
        track.scrollBy({ left: -stepSize(), behavior: "smooth" });
    });
    next.addEventListener("click", function () {
        track.scrollBy({ left: stepSize(), behavior: "smooth" });
    });
    track.addEventListener("scroll", updateControls, { passive: true });
    window.addEventListener("resize", updateControls);

    fetch("api/facebook-reviews.php", { headers: { Accept: "application/json" } })
        .then(function (response) {
            if (!response.ok) throw new Error("Reviews are temporarily unavailable.");
            return response.json();
        })
        .then(function (payload) {
            var reviews = Array.isArray(payload.reviews) ? payload.reviews : [];
            pageUrl = safeFacebookUrl(payload.pageUrl || pageUrl);
            track.replaceChildren();

            if (reviews.length === 0) {
                status.textContent = "No recommendations are available to display yet. Visit the Phoenix Facebook Page to read the latest recommendations.";
                return;
            }

            reviews.forEach(function (review, index) {
                track.appendChild(renderReview(review, index, reviews.length));
            });
            status.textContent = reviews.length + (reviews.length === 1 ? " recommendation. Swipe or use the arrows to browse." : " recommendations. Swipe or use the arrows to browse.");
            controls.hidden = false;
            updateControls();
        })
        .catch(function () {
            status.textContent = "Recommendations are temporarily unavailable. Visit the Phoenix Facebook Page to read them directly.";
        });
}());
