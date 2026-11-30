# Contact page integration notes

## Scope of this update

The Contact page now embeds the official Phoenix Secondary School Facebook Page timeline using Meta's Page Plugin. The embed is loaded lazily and is styled by `css/contact-page-enhancements.css`, which is linked only from `contact.html`.

## Facebook embed: what is and is not live

- The embedded panel displays public posts from the existing Phoenix Secondary School Facebook Page and updates through Facebook's own Page Plugin.
- Meta's Page Plugin currently documents the `timeline`, `events`, and `messages` tabs. It does not provide a Reviews/Recommendations tab in this embed.
- A separate link takes visitors to the Page's Facebook recommendations view. Visitors may need to be logged in to Facebook, and the view depends on recommendations being enabled and visible on the Page.
- An individual Facebook recommendation can only be embedded as a post when its own public post permalink is available. No individual review permalink was included in the supplied project, so this update does not invent or display a fabricated review.

## API permissions and configuration

No Facebook App ID, Graph API access token, server-side API integration, or additional Facebook API permissions are required for the Page Plugin iframe used here. The Facebook Page must remain public and must not have a country or age restriction that prevents the plugin from rendering.

If the school later chooses to use a third-party review aggregation service or a custom Graph API integration to render recommendation data directly, that is a separate integration. It will require the school's own Meta developer/app setup, the provider's documented permissions and access approval, and review by the Page owner. Do not add an access token to client-side HTML or JavaScript.

## Google Maps

The existing Google Maps embed and directions-form behaviour are preserved. Contact-page-only CSS explicitly sets the map wrapper and iframe to `width: 100%` of the available Contact-page content area. No Google Maps API key is used by the existing `output=embed` URL.

## Files changed

- `contact.html` — added the page-only stylesheet, replaced the empty Facebook section with the official Page Plugin and a link to Facebook recommendations, and improved the map iframe's accessible title.
- `css/contact-page-enhancements.css` — new styles loaded only by `contact.html` for the Facebook panel and full-width map sizing.

All other original website files are retained and unchanged.
