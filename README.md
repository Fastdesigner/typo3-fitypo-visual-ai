# fiTypo Visual AI

TYPO3 13.4 / 14.3 extension for existing images in two products: **fiTypo Media** optimises image files, **fiTypo Visual AI** adds AI alt texts and categories on top. The API reports which product the site has booked; the module shows only what it includes. An upgrade from Media to Visual AI is a new order in the same shop; fiCRM then ends the Media agreement.

Open **Content → fiTypo Visual AI** (**Web → fiTypo Visual AI** in TYPO3 13). Before activation, TYPO3 opens the setup screen automatically. Choose **Freischaltcode bestellen** to open the Fastdesign shop in a new tab. Add **fiTypo Media** or **fiTypo Visual AI** to the cart and enter your billing address and TYPO3 domain at checkout. The order automatically triggers an email with a six-digit activation code. Enter it in the TYPO3 tab and select **Aktivieren** within 30 minutes. One activation covers the whole TYPO3 installation, including all its sites and languages. The page selected in TYPO3’s page tree does not matter: the activation form lists the base domain of every configured site (also when a preview base variant is active), and the module redeems the code for whichever of them it was ordered for. A domain without a code does not use up an attempt. The module then saves the API credential beside TYPO3's own settings in `system/fitypo-media.php` of the configuration folder (`config/` with Composer, `typo3conf/` without) and opens the media view. The file is PHP, so a web request to it returns nothing even where the folder lies inside the document root.

## Automatic processing

After activation the plugin works on its own and needs no cron job on the web server. fiCRM has the fiCompress runner look in on the site: whenever it reports open images, and otherwise at the latest six hours after its last report, because its heartbeat asks to be woken (`media.wake`). Each look-in through `/mcp.php` is the site's work step: it writes finished alt texts, takes on new images across all pages with images in visible content elements, starts up to two analyses (Visual AI) and reports its image demand to the fiCMS API. Every finished analysis calls back and starts the next one, so alt texts keep coming between look-ins, up to 10 per calendar day for the whole installation (`Analysis::DAILY`). File sizes have no daily limit. The API answers only to the activated domain, so analyses for the installation's other sites name that domain's endpoints. Activation runs the first step at once.

- **Alt text (Visual AI):** TYPO3 sends each image together with the site's business profile and the title, language and text of that specific usage. The returned alt text is written to the reference with the DataHandler. If an editor changes the alt text while the analysis runs, the editor's text stays. Failed analyses retry twice, at least 15 minutes apart. Each job keeps the previous alt text in `source_alt` and the context it was written from. The text names the page topic the image illustrates, with the company name where the page presents the pictured place, offer or people as the company's own, so it serves screen readers and search alike. When the business profile, page title, heading, text at the image or this guidance changes, the image is described again, unless an editor has changed the AI text since; it keeps its current text until the new one arrives.
- **Categories (Visual AI):** with each alt text the AI returns two to five tags. They become TYPO3 categories below the root category „fiTypo Bildthemen“ on the file's metadata; a file used several times gets the tags of all its uses. Categories an editor assigns elsewhere stay untouched.
- **File size:** visitors load the resized and cropped files TYPO3 processes for each page, so fiTypo optimises exactly those. While a page renders, its processed images are recorded; a cached page whose images have none yet is refreshed at most once a week so its next visit records them. The fiCompress runner picks the site up through fiCRM, fetches up to 20 of these files from `/mcp.php` (`get` media `pending-optimization`) and posts a ZIP with AVIF files to `/api/compress`; both endpoints answer only the installation's own API bearer. A smaller AVIF is saved as a separate FAL file under `user_upload/fitypo-optimized`, and the affected pages' caches are cleared. From then on pages link the AVIF instead of TYPO3's file, while access is active. Originals, references and the images for social link previews (og:image, twitter:image) stay unchanged.

**Content → fiTypo Visual AI** shows for the whole installation, in one row where the width allows, the share of described images as a donut, the file size before and after optimisation as tiles, and per day since the first finished job the running totals of described images and saved file size (TYPO3's Chart.js from EXT:dashboard; without it a table shows the same values). Below, the selected page's images can be filtered by category; without a selection in the page tree the view shows the first test page with images, or the first page with images. Each test page's title opens its images. Images waiting for a description are grayscale; described images appear in colour with their new alt text, and a click on an image opens it large with its alt text, the alt text before fiTypo, its categories, the heading and text the description was based on, and its file size before and after. The company profile used for all images stands once above them and links to TYPO3's site settings editor. Optimised files show their saving in percent. The view refreshes itself while work is pending. With fiTypo Media alone the view shows the file sizes and their course only; images turn from grayscale to colour once fiCompress has handled them, and a link leads to the Visual AI upgrade in the shop.

The optional **fiTypo** TYPO3 site set (`fastdesign/fitypo-media`) exposes the company name and description in the site's settings. Otherwise the plugin uses the configured website title and the root page's description.

The host must serve `/fitypo-media/mcp`, `/webhook/ai-run`, `/mcp.php` and `/api/compress` through TYPO3. The first is protected by a per-job bearer and supplies only the media skill and a reply tool. The second acknowledges signed API completion reports; the last two serve the fiCompress runner. All four answer with their JSON alone, also when another extension prints something first, such as the byte order mark of a PHP file.

## Test pages

For a reversible test, open **Content → fiTypo Visual AI** (**Web → fiTypo Visual AI** in TYPO3 13), select a page in the page tree and choose **Nur Seitentitel**, then **+ Seitentitel** for every further page. This also works on the setup screen before entering an activation code. Only those exact pages and all their translations are processed; child pages are not included automatically. Selecting a translated page also includes its original and the other translations. Remove a test page with its title chip’s × control, independently of the page currently selected in the tree. Removing the last test page or choosing **Alle Seiten freigeben** requires one confirmation: an empty selection means the whole activated installation, across every site.

The same scope applies to AVIF delivery, rendered-variant discovery, compression, Visual AI writes and tags, the work runner, image demand and the module statistics. Existing waiting jobs outside the selected pages wait until they are included again. Both setup and overview show the test pages as removable title chips. The add button names only the page actually selected in the tree, with its site host when multiple sites exist. The activation fallback never becomes an implicit test-page selection. Scope owns the selection in TYPO3’s database Registry (`fitypo_scope` / `test_pages`); deployment-generated extension configuration cannot overwrite it. Changing the list does not undo earlier results; use **fiTypo zurücksetzen…** to remove them.

## Reset

An administrator can choose **fiTypo zurücksetzen…** at the end of the module and confirm once. This action appears only when there is a local activation or fiTypo data to undo. The command line uses the same reset:

```sh
vendor/bin/typo3 fitypo:reset
# Unattended execution:
vendor/bin/typo3 fitypo:reset --force
```

Reset always covers the entire installation, including every site and language, even in test mode. It first stops local processing and delivery. Each alt text still equal to fiTypo's last applied text is restored from the earliest job's `source_alt`; text an editor changed afterwards stays. It removes the categories below „fiTypo Bildthemen“ and that root, preserving categories outside that tree and their assignments. It deletes generated AVIF files through FAL, removes the empty `user_upload/fitypo-optimized` folder, flushes all affected page caches and clears fiTypo's tables and operational registry entries. The test-page selection stays in its separate Registry namespace, so reactivation keeps the same boundary. Originals stay untouched.

The result reports restored alt texts, editor changes kept, categories and files removed, and pages flushed. A partial failure keeps the journal for a safe retry. Reset can be run again. It also removes `system/fitypo-media.php` from TYPO3's configuration folder; **a new activation code is needed to restart**. The extension can then be removed normally.

## Install

Install it like any other TYPO3 extension. The package is public; activation and all paid functions are gated by the order and activation code, not by access to the code.

**TYPO3 without Composer:** open **System → Extensions**, switch to **Get Extensions**, choose **Update now** if the list is empty or older than a day, search for **fiTypo** and select **Import and Install**. TYPO3 downloads the extension from the [TYPO3 Extension Repository](https://extensions.typo3.org/extension/fitypo), activates it and creates its tables. Updates appear in the same module.

Without access to the TYPO3 Extension Repository, download `fitypo_<version>.zip` from the [latest release](https://github.com/Fastdesigner/typo3-fitypo-visual-ai/releases/latest) and upload it with **Upload Extension** in the same module. On a fresh TYPO3 14.3 installation without any extension of its own, TYPO3 cannot install an uploaded file in the same step and reports "Extension fitypo is not available". Then clear **Install extensions automatically after download from TER or file upload** under **System → Settings → Configure extensions… → extensionmanager**, upload the file, click **Activate** in the fiTypo row and switch the option on again.

**TYPO3 with Composer** ([Packagist](https://packagist.org/packages/fastdesign/fitypo-media)); TYPO3 does not install extensions through the backend in this mode:

```sh
composer require fastdesign/fitypo-media:^0.4
vendor/bin/typo3 extension:setup -e fitypo
```

Only TYPO3 administrators in the live workspace can open the module. The person ordering or activating the token does not have to enter any background processing settings.
