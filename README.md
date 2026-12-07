# fiTypo Visual AI

TYPO3 14.3 pilot for existing images. Open **Content → fiTypo Visual AI**. Before activation, TYPO3 opens the setup screen automatically. Choose **Freischaltcode bestellen** to open the Fastdesign shop in a new tab. Add **fiTypo Visual AI** to the cart and enter your billing address and TYPO3 domain at checkout. The order automatically triggers an email with a six-digit activation code. Enter it in the TYPO3 tab and select **Aktivieren** within 30 minutes. The module redeems it for the configured domain, saves the API credential privately under `config/system/ficms-media-token` and opens the media view.

## Automatic processing

After activation the plugin works on its own. Schedule `vendor/bin/typo3 ficms-media:work` (on UD Media: `bin/worker.php`) every minute. Each run takes on up to 40 new jobs across all pages with images in visible content elements and starts up to five analyses.

- **Alt text:** TYPO3 sends each image together with the site's business profile and the title, language and text of that specific usage. The returned alt text is written to the reference with the DataHandler. If an editor changes the alt text while the analysis runs, the editor's text stays. Failed analyses retry twice, at least 15 minutes apart. Each job keeps the previous alt text in `source_alt` and the context it was written from. The text names the page topic the image illustrates, with the company name where the page presents the pictured place, offer or people as the company's own, so it serves screen readers and search alike. When the business profile, page title, heading, text at the image or this guidance changes, the image is described again, unless an editor has changed the AI text since; it keeps its current text until the new one arrives.
- **Categories:** with each alt text the AI returns two to five tags. They become TYPO3 categories below the root category „fiTypo Bildthemen“ on the file's metadata; a file used several times gets the tags of all its uses. Categories an editor assigns elsewhere stay untouched.
- **File size:** every supported original is queued once for fiCompress. A smaller AVIF is saved as a separate FAL file under `user_upload/ficms-optimized`; the original and its references remain unchanged. On the internal pilot, the adapter `typo3_pilot.py` in the fiCompress repository on Fastmini exchanges jobs over the authenticated SSH connection with `vendor/bin/typo3 ficms-media:compress`; a hosted runner for public customer installations is outside this pilot.

**Content → fiTypo Visual AI** shows for the whole installation, in one row where the width allows, the share of described images as a donut, the file size before and after optimisation as tiles, and per day since the first finished job the running totals of described images and saved file size (TYPO3's Chart.js from EXT:dashboard; without it a table shows the same values). Below, the selected page's images can be filtered by category. Images waiting for a description are grayscale; described images appear in colour with their new alt text, and a click on an image opens it large with its alt text, the alt text before fiTypo, its categories, the heading and text the description was based on, and its file size before and after. The company profile used for all images stands once above them and links to TYPO3's site settings editor. Optimised files show their saving in percent. The view refreshes itself while work is pending.

The optional **fiTypo Visual AI** TYPO3 site set exposes the company name and description in the site's settings. Otherwise the plugin uses the configured website title and the root page's description.

The host must serve `/ficms-media/mcp` and `/webhook/ai-run` through TYPO3. The first is protected by a per-job bearer and supplies only the media skill and a reply tool. The second acknowledges signed API completion reports.

## Install

The package is currently distributed from the source directory. Copy `ficms-media` into `packages/ficms-media` of the TYPO3 Composer project. When the project does not already have a path repository for `packages/*`, add this one:

```sh
composer config repositories.ficms-media path packages/ficms-media
```

Install and initialize it:

```sh
composer require fastdesign/ficms-media:0.1.0
vendor/bin/typo3 extension:setup -e ficms_media
```

Only TYPO3 administrators in the live workspace can open the test module. The operator sets up background processing for the pilot. The person ordering or activating the token does not have to enter any background processing settings.
