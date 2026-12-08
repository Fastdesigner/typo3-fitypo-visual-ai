# fiTypo

TYPO3 14.3 extension for existing images in two products: **fiTypo Media** optimises image files, **fiTypo Visual AI** adds AI alt texts and categories on top. The API reports which product the site has booked; the module shows only what it includes. An upgrade from Media to Visual AI is a new order in the same shop; fiCRM then ends the Media agreement.

Open **Content → fiTypo**. Before activation, TYPO3 opens the setup screen automatically. Choose **Freischaltcode bestellen** to open the Fastdesign shop in a new tab. Add **fiTypo Media** or **fiTypo Visual AI** to the cart and enter your billing address and TYPO3 domain at checkout. The order automatically triggers an email with a six-digit activation code. Enter it in the TYPO3 tab and select **Aktivieren** within 30 minutes. The module redeems it for the configured domain, saves the API credential beside TYPO3's own settings in `system/fitypo-media.php` of the configuration folder (`config/` with Composer, `typo3conf/` without) and opens the media view. The file is PHP, so a web request to it returns nothing even where the folder lies inside the document root.

## Automatic processing

After activation the plugin works on its own and needs no cron job on the web server. fiCRM has the fiCompress runner look in on the site: whenever it reports open images, and otherwise at the latest six hours after its last report, because its heartbeat asks to be woken (`media.wake`). Each look-in through `/mcp.php` is the site's work step: it writes finished alt texts, takes on up to 40 new jobs across all pages with images in visible content elements, starts up to two analyses (Visual AI) and reports its image demand to the fiCMS API. Every finished analysis calls back and starts the next one, so alt texts keep coming between look-ins. Activation runs the first step at once.

- **Alt text (Visual AI):** TYPO3 sends each image together with the site's business profile and the title, language and text of that specific usage. The returned alt text is written to the reference with the DataHandler. If an editor changes the alt text while the analysis runs, the editor's text stays. Failed analyses retry twice, at least 15 minutes apart. Each job keeps the previous alt text in `source_alt` and the context it was written from. The text names the page topic the image illustrates, with the company name where the page presents the pictured place, offer or people as the company's own, so it serves screen readers and search alike. When the business profile, page title, heading, text at the image or this guidance changes, the image is described again, unless an editor has changed the AI text since; it keeps its current text until the new one arrives.
- **Categories (Visual AI):** with each alt text the AI returns two to five tags. They become TYPO3 categories below the root category „fiTypo Bildthemen“ on the file's metadata; a file used several times gets the tags of all its uses. Categories an editor assigns elsewhere stay untouched.
- **File size:** every supported original is queued once for fiCompress. Like a fiCMS website, the plugin reports the open queue and the images finished per day in its API heartbeat. The fiCompress runner picks the site up through fiCRM, fetches up to 20 originals from `/mcp.php` (`get` media `pending-optimization`) and posts a ZIP with AVIF files to `/api/compress`. Both endpoints answer only the installation's own API bearer. A smaller AVIF is saved as a separate FAL file under `user_upload/fitypo-optimized`; the original and its references remain unchanged.

**Content → fiTypo** shows for the whole installation, in one row where the width allows, the share of described images as a donut, the file size before and after optimisation as tiles, and per day since the first finished job the running totals of described images and saved file size (TYPO3's Chart.js from EXT:dashboard; without it a table shows the same values). Below, the selected page's images can be filtered by category. Images waiting for a description are grayscale; described images appear in colour with their new alt text, and a click on an image opens it large with its alt text, the alt text before fiTypo, its categories, the heading and text the description was based on, and its file size before and after. The company profile used for all images stands once above them and links to TYPO3's site settings editor. Optimised files show their saving in percent. The view refreshes itself while work is pending. With fiTypo Media alone the view shows the file sizes and their course only; images turn from grayscale to colour once fiCompress has handled them, and a link leads to the Visual AI upgrade in the shop.

The optional **fiTypo** TYPO3 site set (`fastdesign/fitypo-media`) exposes the company name and description in the site's settings. Otherwise the plugin uses the configured website title and the root page's description.

The host must serve `/fitypo-media/mcp`, `/webhook/ai-run`, `/mcp.php` and `/api/compress` through TYPO3. The first is protected by a per-job bearer and supplies only the media skill and a reply tool. The second acknowledges signed API completion reports; the last two serve the fiCompress runner.

## Install

Install it like any other TYPO3 extension. The package is public; activation and all paid functions are gated by the order and activation code, not by access to the code.

**TYPO3 without Composer:** open **System → Extensions**, switch to **Get Extensions**, choose **Update now** if the list is empty or older than a day, search for **fiTypo** and select **Import and Install**. TYPO3 downloads the extension from the [TYPO3 Extension Repository](https://extensions.typo3.org/extension/fitypo), activates it and creates its tables. Updates appear in the same module.

Without access to the TYPO3 Extension Repository, download `fitypo_<version>.zip` from the [latest release](https://github.com/Fastdesigner/typo3-fitypo-visual-ai/releases/latest) and upload it with **Upload Extension** in the same module. On a fresh TYPO3 14.3 installation without any extension of its own, TYPO3 cannot install an uploaded file in the same step and reports "Extension fitypo is not available". Then clear **Install extensions automatically after download from TER or file upload** under **System → Settings → Configure extensions… → extensionmanager**, upload the file, click **Activate** in the fiTypo row and switch the option on again.

**TYPO3 with Composer** ([Packagist](https://packagist.org/packages/fastdesign/fitypo-media)); TYPO3 does not install extensions through the backend in this mode:

```sh
composer require fastdesign/fitypo-media:^0.2
vendor/bin/typo3 extension:setup -e fitypo
```

Only TYPO3 administrators in the live workspace can open the test module. The person ordering or activating the token does not have to enter any background processing settings.
