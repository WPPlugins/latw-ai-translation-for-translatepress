=== LATW AI Translation for TranslatePress – Automatic Translation with OpenAI & Gemini ===
Contributors: szymon0zawadzki
Tags: translatepress, ai translation, automatic translation, auto translate, openai
Requires at least: 6.2
Tested up to: 7.2
Stable tag: 1.4.2
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatic AI translation for TranslatePress with your own API key: translate whole pages in the background, or on the fly as TranslatePress's engine.

== Description ==

https://youtu.be/KecYSt9PxDQ

[LATW AI Translation for TranslatePress](https://latw.ai/latw-ai-translation-for-translatepress/) adds automatic AI translation to the TranslatePress site you already have. TranslatePress keeps your languages, the language switcher, the visual translation editor and your multilingual URLs. This plugin fills in the translations.

Use it in two ways, or both. Pick it as the engine under **TranslatePress > Settings > Automatic Translation**, and pages are translated as visitors open them. Or open the plugin's **Pages** screen, tick the languages and translate whole pages in the background, before anyone visits them.

Translations are written into TranslatePress's own tables, so they show up in its visual editor and can be corrected there like any other translation.

= Why LATW for TranslatePress =

* **Your own API key, no word quota.** OpenAI, Google Gemini, Google Translate, the free MyMemory, or LATW Cloud with no API key at all. Pro adds Claude, DeepL and your own model. The provider bills you directly, at their price. We add no credits, no word packs and nothing on top.
* **Whole pages, translated in the background.** The Pages screen shows how many strings each page still has untranslated in every language. One click queues the page, and the job finishes on your server even after you close the tab.
* **Built into TranslatePress itself.** It appears as an engine in TranslatePress's own Automatic Translation settings, and adds a **Translate with AI** button to the TranslatePress visual editor.
* **Your hand corrections are safe.** A normal translation only fills in strings that have no translation yet. A string you corrected in the TranslatePress editor is never sent to the model and never overwritten, unless you ask for a page to be translated again from scratch including your corrections, or confirm that an assistant connected over MCP (Pro) may replace that one string.
* **You see what every translation cost.** The History screen records the model, the tokens and the actual cost of each job.
* **Works with the free TranslatePress.** No paid TranslatePress add-on is needed for AI translation.
* **The free version is not a trial.** Unlimited translations into every language set up in TranslatePress, with no expiry.

= Three ways to translate =

* **With your own API key (free).** Paste an OpenAI, Gemini or Google Translate key, or start with MyMemory, which needs no key. The provider bills you directly.
* **With [LATW Cloud](https://latw.ai/cloud/) (free plugin, pay per word).** Click **Connect with LATW** and AI translates on LATW's servers. You don't need an API key, a Pro licence or a working WP-Cron. Your first connected site gets 10,000 free words to try it. LATW Cloud is an optional paid service (see Third-Party Services below).
* **With Pro.** Every current model from OpenAI, Anthropic and Google, plus DeepL, bulk translation, automatic translation of new content, a glossary, and translation straight from your Claude or ChatGPT chat.

= How it plugs into TranslatePress =

TranslatePress does not translate posts. It renders the page, collects the text from the finished HTML and stores every string in its own tables, one per language. This plugin works on those same strings:

* **As a TranslatePress translation engine.** Pages are translated by your chosen AI model as visitors open them, exactly like TranslatePress's built-in engines, with its character counter, its daily limit and its translation log still in charge.
* **As a batch queue.** The **Pages** screen groups TranslatePress's strings by page and translates them ahead of time, in the background. Text that belongs to no single page — the sidebar, widgets, menus, the header and the footer — and theme and plugin interface strings (gettext) are translated the same way from the **String Translation** screen.

Because TranslatePress reads the finished page rather than the editor's storage format, page builders need no special handling. Elementor, Bricks, Divi, the block editor and the rest are translated from what they render.

= Who it is for =

* Site owners on TranslatePress who want the whole site translated by AI without buying word packs
* Agencies running client sites on TranslatePress that want translation cost on a metered API key instead of a subscription
* Sites built with Elementor, Bricks, Divi or any other builder, since TranslatePress translates what the page renders
* Anyone who wants their content to travel only between their own server and one named provider

= Features =

**What it translates**

Whatever TranslatePress itself collects and lets you translate:

* Page content: text, headings, buttons, image captions and titles, whichever theme or page builder rendered them. Image alt texts too when TranslatePress's SEO Pack add-on collects them
* Interface strings of your theme and plugins (gettext), by text domain
* Page titles and meta descriptions, as TranslatePress collects them
* URL slugs of pages, products, posts and categories, when TranslatePress's SEO Pack add-on is active: made from the translated title, and only where a page has no translated slug yet

**Engines**

* **Language models:** OpenAI and Google Gemini (selected low-cost models in free), Anthropic Claude and every current model *(Pro)*
* **Machine translation:** Google Translate, MyMemory (free, no key), DeepL *(Pro)*
* **Your own model or any OpenAI-compatible API:** a model on your own server, OpenRouter, Groq *(Pro)*
* **LATW Cloud:** no API key, pay per word

**Workflow**

* TranslatePress translation engine: translate new text on the fly as pages are opened
* Pages screen: untranslated strings per page and per language, one-click translation into several languages. Filter by language and by translation state (not translated yet, outdated), and sort by title or last modified date
* Translate Again: translate a finished page again, replacing its machine translations and keeping your hand corrections, replacing only the machine translations LATW did not make, or replacing everything from scratch. Its window lists 20, 50, 100 or 200 pages at a time
* Preview strings: next to the languages of every page and taxonomy term, see each string with its translation and who made it (not translated, translated automatically, translated with LATW, translated by hand), and which strings a translation would send in each mode, before anything is sent
* String Translation screen: page strings and theme and plugin strings, translated in batches. Filter for text shared by the whole site (sidebar, menus, header, footer) or for image texts (alt texts, captions, titles), select everything that matches, and translate it again with the same choices as on the Pages screen
* Media screen: your Media Library images with their alt text, caption and where they are used, and, for each language, how many of their texts are translated. Filter by where an image is used or by translation status, sort and search, preview every text of an image with its translations, and translate many images at once. A text shared by several images is translated once
* URL slugs: with TranslatePress's SEO Pack, a translated page or category gets a slug made from its translated title. Existing translated slugs are never changed by a translation. Switch it off under Settings > Translation > URL slugs. Regenerate existing slugs from the translated titles on purpose *(Pro)*
* Image texts: translated together with the page by default. Switch that off under Settings > Translation to translate pages first and their images' texts later, from the String Translation screen
* **Translate with AI** in the TranslatePress visual editor: fill a single translation, check it, then save
* Processing modes: Synchronous, Background and Batch at roughly half the price (OpenAI)
* A manual "Check Responses" button for hosts where WP-Cron does not run
* Bulk translation: queue many pages in one action, keeping your selection across pages of the list, or select every page that matches the filters at once *(Pro)*
* Automatic translation: new posts translated after publishing, and new text as TranslatePress collects it, within a daily limit you set *(Pro)*
* Translate from your Claude or ChatGPT chat: no API key and no per-token cost *(Pro)*

**Control and cost**

* Hand corrections are kept: a normal translation only fills in strings with no translation. Translate Again keeps them too, unless you choose to replace everything, and it says so before it starts. With Pro, an assistant connected over MCP can correct a string you name, and replaces a hand correction only when you confirm it
* Website description: tell the model once what your site is about, and every translation uses it
* Custom prompt and glossary to control tone and lock terminology *(Pro)*
* The cost of every job is recorded, priced against the engine and model that produced it
* Translation history: what was sent, what came back, status and errors

= Free vs Pro =

The free version is not a trial. It translates unlimited content into **every language you have set up in TranslatePress**, permanently.

**Free**

* Unlimited translations, every TranslatePress language
* The TranslatePress translation engine, for on-the-fly translation
* Page-by-page translation in the background
* Page strings and theme and plugin (gettext) strings
* Translate with AI in the TranslatePress visual editor
* Translation history and per-job cost tracking
* All processing modes, including Batch at roughly half price (OpenAI)
* Engines: MyMemory, Google Translate, selected OpenAI and Gemini models
* LATW Cloud

**Pro**

Everything in free, plus:

* Every current model from OpenAI, Anthropic (Claude) and Google (Gemini)
* DeepL
* Your own model, or any OpenAI-compatible API: a model on your own server, OpenRouter, Groq
* Translate from your Claude or ChatGPT chat, with no API key and no extra token cost
* Bulk translation
* Automatic translation of new content
* Editable translation prompt and glossary
* Premium support

Pro is an add-on: it installs next to this plugin and adds its features to the screens you already know. [Get Pro](https://latw.ai/latw-ai-translation-for-translatepress/)

= LATW Cloud =

With [LATW Cloud](https://latw.ai/cloud/), your server doesn't call an AI provider or wait for WP-Cron to collect the answer. LATW's servers read the text from your site, translate it and write the translation back into TranslatePress, so long pages and large batches no longer depend on your host's timeouts.

LATW Cloud is a good fit if:

* you don't want to create an account with an AI provider or generate your own API key (pay with LATW Credits instead),
* WP-Cron doesn't run reliably on your site,
* your server is small and you don't want translations to load it,
* you want to manage translations for several sites from one dashboard.

**Connecting.** Under AI Translation → Settings → General, pick LATW Cloud as the engine and click **Connect with LATW**. A window opens where you sign in to your LATW account and authorize the site. The plugin does the rest and checks that LATW Cloud can reach your site. No Pro licence is needed.

**What it translates.** The pages you translate from the Pages screen, the strings you send from the String Translation screen, and, started from LATW Cloud itself, whole pages and the theme and plugin strings of any text domain. The model, LATW Credits or your own API key, the prompt, the glossary, the website description and the target languages are set per site in LATW Cloud. As with every engine, a normal translation never overwrites a string you corrected by hand. "Translate again" in LATW Cloud translates the whole page or text domain from scratch, the same as Translate Again with "Everything, from scratch" on the Pages screen, and replaces your hand corrections too.

**What changes while connected.** LATW Cloud works in jobs rather than while a page loads. Translating new text as visitors open pages (this plugin as TranslatePress's automatic translation engine) and the Translate with AI button in the TranslatePress editor are therefore paused. New text on a page stays untranslated until you translate the page from the Pages screen or from LATW Cloud. Everything comes back as it was when you disconnect.

**Requirements.** The site must be reachable from the internet. If a security plugin, firewall or password protection blocks access, LATW Cloud tells you when you connect or click Test connection.

**Your data.** LATW Cloud does not store your source texts. They are processed only while a translation is running. Finished translations are written straight back to your site. A translation is stored on LATW's servers only when your site can't be reached at that moment. In that case it is kept for up to 7 days until it can be delivered, and then deleted.

**Cost.** LATW Cloud prices each job by the number of words and charges it in LATW Credits, or your provider bills you directly if you use your own API key in LATW Cloud. Current prices are at [latw.ai/cloud](https://latw.ai/cloud/). Translations made by LATW Cloud show as "LATW Cloud" in this plugin's History.

= Other LATW Translation Plugins =

Using a different multilingual setup on another site? Try our sister plugins on WordPress.org:

* [LATW Multilingual](https://wordpress.org/plugins/latw-multilingual/)
* [LATW AI Translation for WPML](https://wordpress.org/plugins/latw-ai-translator-for-wpml/)
* [LATW AI Translation for Polylang](https://wordpress.org/plugins/latw-ai-translation-for-polylang/)
* [LATW AI Translation for Loco Translate](https://wordpress.org/plugins/latw-ai-translation-for-loco-translate/)

= Requirements =

* WordPress 6.2 or higher
* PHP 7.4 or higher
* [TranslatePress](https://wordpress.org/plugins/translatepress-multilingual/) 3.0 or higher, with at least two languages configured. This is an add-on for TranslatePress, not a standalone translation plugin.
* An API key for the engine you choose. MyMemory needs none, and LATW Cloud needs a LATW account instead.
* Working WP-Cron, or a real server cron job calling wp-cron.php, for background translation. If neither is available, the plugin offers a manual "Check Responses" button instead. With LATW Cloud, WP-Cron only prepares the pages you queue, and while an AI Translator screen is open they are prepared even without it.

= Third-Party Services =

Content is sent only to the engine you selected in the plugin settings. For batch translation, that happens only when you start a translation. When you select this plugin as TranslatePress's automatic translation engine, TranslatePress sends the untranslated strings of a page through it when that page is opened in another language — the same as with TranslatePress's built-in engines. Every request goes directly from your WordPress server to that provider — except with LATW Cloud, described last, where LATW's servers do the translating.

**OpenAI API**

* Service URL: [https://api.openai.com/](https://api.openai.com/)
* Privacy Policy: [https://openai.com/privacy/](https://openai.com/privacy/)
* Terms of Use: [https://openai.com/terms/](https://openai.com/terms/)

**Google Gemini API**

* Service URL: [https://generativelanguage.googleapis.com/](https://generativelanguage.googleapis.com/)
* Privacy Policy: [https://policies.google.com/privacy](https://policies.google.com/privacy)
* Terms of Use: [https://ai.google.dev/gemini-api/terms](https://ai.google.dev/gemini-api/terms)

**Google Cloud Translation API**

* Service URL: [https://translation.googleapis.com/](https://translation.googleapis.com/)
* Privacy Policy: [https://policies.google.com/privacy](https://policies.google.com/privacy)
* Terms of Use: [https://cloud.google.com/terms](https://cloud.google.com/terms)

**MyMemory (Translated S.r.l.)**

* Service URL: [https://api.mymemory.translated.net/](https://api.mymemory.translated.net/)
* Privacy Policy and Terms of Use: [https://mymemory.translated.net/terms-and-conditions](https://mymemory.translated.net/terms-and-conditions)
* Usage limits: [https://mymemory.translated.net/doc/usagelimits.php](https://mymemory.translated.net/doc/usagelimits.php)

**LATW Cloud**

Only when you connect the site to it. LATW's servers then read the text of the items you translate from your site through the WordPress REST API, have it translated by the AI model chosen for the site, and write the translation back (see LATW Cloud above).

* Service URL: [https://app.latw.ai/](https://app.latw.ai/)
* Privacy Policy: [https://latw.ai/privacy-policy/](https://latw.ai/privacy-policy/)
* Terms of Use: [https://latw.ai/terms-of-service/](https://latw.ai/terms-of-service/)

== Installation ==

= Quick start =

1. Install and activate TranslatePress, and add at least one language besides your default one.
2. Install and activate LATW AI Translation for TranslatePress.
3. Go to **AI Translation > Settings**, choose an engine and paste its API key. Starting with MyMemory needs no key at all.
4. Optionally write a short website description, so the language model knows what kind of site it is translating.
5. Either select **LATW AI Translation** as the engine under **TranslatePress > Settings > Automatic Translation**, or open **AI Translation > Pages**, pick a page and its target languages, and click **Translate**.

Background translations arrive on their own. Check **History** to see what was sent, what came back, and what each job cost.

= Adding Pro =

Pro is a separate add-on plugin that runs alongside this one. Install this plugin first, then upload the Pro .zip under **Plugins > Add New > Upload Plugin** and activate it. Bulk translation, automatic translation, the glossary, the editable prompt, the extra engines, the custom endpoint and MCP appear on the screens you already know. There is no second settings page and nothing to migrate.

= Where to get an API key =

The settings screen links straight to the right page for each engine, with step-by-step instructions:

* OpenAI — [platform.openai.com/api-keys](https://platform.openai.com/api-keys)
* Google Gemini — [aistudio.google.com/apikey](https://aistudio.google.com/apikey)
* Google Translate — a Google Cloud API key with the Cloud Translation API enabled
* MyMemory — no key required
* Custom endpoint *(Pro)* — whatever your provider issues, for example [openrouter.ai/keys](https://openrouter.ai/keys) or [console.groq.com/keys](https://console.groq.com/keys); a model on your own server usually needs no key

== Frequently Asked Questions ==

= Do I need TranslatePress? =

Yes. This is an add-on for [TranslatePress](https://wordpress.org/plugins/translatepress-multilingual/), not a standalone translation plugin. It needs TranslatePress active with at least two languages, and does nothing without it.

= Does it work with the free TranslatePress, or only the paid versions? =

Both. Everything works with the free TranslatePress. The only thing that needs a paid TranslatePress add-on is slug translation, which TranslatePress itself offers only with its SEO Pack.

= Should I use it as a TranslatePress engine, or translate in the background? =

Either, or both. As a TranslatePress engine, a page is translated when a visitor first opens it in another language. It is simple, but the first visitor waits while the model answers. The Pages screen does the same work ahead of time, in the background, and can use OpenAI's Batch API for roughly half the price. Many sites translate their existing pages from the Pages screen and leave the engine on for whatever appears later. A site connected to LATW Cloud translates from the Pages screen only: the engine is paused while it is connected.

= Why is a page missing from the Pages screen, or showing fewer strings than I expected? =

TranslatePress learns a page's text when that page is rendered in a translated language. Until then there is nothing for the plugin to translate. Open the page once in any of your translated languages, and it appears on the Pages screen with its string counts. Text that only shows up for some visitors, or only after an interaction, is collected when TranslatePress first sees it. Text in the sidebar, menus, header and footer is never counted for a page: see "Why are my sidebar, menus, header or footer not translated with the page?" below.

= Will it overwrite translations I corrected by hand? =

Not unless you ask it to. A normal translation only fills in strings TranslatePress has no translation for. A string you edited in the TranslatePress editor, and a theme string translated by its own language file, are never sent to the engine and never written over.

**Translate Again** on the Pages screen translates a page that is already translated again, in the languages you pick. On the Taxonomy Translation, Media and String Translation screens the same choice is in the window that **Translate Selected** opens, and works on the rows you select, in the languages ticked in those rows: tick the languages that are already translated too if you want them replaced. It asks what to replace:

* **Machine translations only** (the default) replaces every machine translation of the page — whichever engine made it, including TranslatePress's own — and keeps the strings you corrected by hand.
* **Machine translations, except those made with LATW** replaces the machine translations other engines made and fills in what is missing, but keeps every string this plugin has already translated, and your hand corrections. Use it when many pages or products share the same text: a paragraph translated with one product is not translated again, or changed, when you redo the next one. It is available a few minutes after you install or update the plugin, once it has read which translations it made earlier.
* **Everything, from scratch** replaces every translation the page has, including the ones you corrected by hand. For a theme or plugin string it also replaces a translation that came from a language file. "Translate again" in LATW Cloud works this way too.

The confirmation says which one is about to run before anything is sent. To add only the missing translations, use Translate on the Pages list instead.

To see beforehand what a choice would replace, click **Preview strings** next to the languages of a page on the Pages screen or of a term on the Taxonomy Translation screen. It lists every string with its translation and its status, and for the choice you pick says which strings would be sent and why the others are kept. It sends and changes nothing. A string TranslatePress marks as translated by hand is shown as such even if you never corrected it yourself, for example because it was saved in TranslatePress's translation editor; only "Everything, from scratch" replaces it.

With Pro, an assistant connected over MCP can also correct the translation of a string you point it to. That changes only the string named, and a string you corrected by hand is replaced only after the assistant shows you your correction and you confirm. Its correction is then kept like one of yours.

= Why are my sidebar, menus, header or footer not translated with the page? =

TranslatePress links a piece of text to a page only when it is part of that page's own title and content. Text that appears on many pages — the sidebar and its widgets, menus, the header, the footer — belongs to no single page, so translating a page on the Pages screen leaves it out, however often you run it.

Translate it on the **String Translation** screen instead. Under **Page strings**, set **Appears in** to "Sidebar, menus, header, footer", tick every row, then choose **Select all strings that match the filters** and **Translate Selected**. Up to 1,000 strings are queued per run; run it again for the rest. To redo older machine translations of that text, set the status filter to "Translated automatically", tick the languages you want redone and choose one of the "Translate again" options in the window Translate Selected opens.

The text has to be collected first: TranslatePress learns it the first time a page that shows it is opened in a translated language, by a visitor or by you. A sidebar that only appears on some pages, such as the shop, is collected once one of those pages has been opened.

= What can I do with the free version? =

Translate unlimited content into every language configured in TranslatePress, using MyMemory, Google Translate, selected low-cost OpenAI and Gemini models, or LATW Cloud. Use it as TranslatePress's engine, page by page from the Pages screen, string by string, or from the TranslatePress editor. It is not a trial and it does not expire.

= How much does translation actually cost? =

It depends on the engine and the volume. You pay the provider directly, at their rates. Language models bill per token, Google Translate bills per character, MyMemory is free within its quota. As a rough guide, on our test site a short blog post cost about $0.0002 and an Elementor home page about $0.0003 per language with GPT-6 Luna. Every completed job records what it actually cost, so the History screen shows real figures for your own content rather than an estimate. Translation done through the TranslatePress engine is counted by TranslatePress's own character counter and daily limit.

= Is my content sent anywhere else? =

No. Content goes from your server to the engine you selected and back. It does not pass through our servers, and we neither see nor store it. The exception is the optional LATW Cloud engine, if you connect it: LATW's servers then read the text from your site, have it translated by the AI model chosen for the site and write the translation back. Source texts are not stored. A translation is kept on LATW's servers only while your site can't be reached to receive it, for up to 7 days (see LATW Cloud above).

= Which engine should I choose? =

If quality on nuanced content matters most, use a language model: OpenAI or Gemini. It follows the translation prompt and your website description, and keeps tone consistent. If you are pushing large volumes of straightforward text and cost is the priority, Google Translate is cheaper and faster, and MyMemory is free within its daily quota.

= Can I switch engines later? =

Yes, at any time. Each engine keeps its own key and model setting, so switching back does not mean re-entering anything.

= Do Google Translate and MyMemory use the prompt? =

No. They ignore the translation prompt and the website description. They are machine translation engines rather than language models, so there is nothing to prompt.

= Can I customise the translation prompt? =

This plugin ships one prompt, and the Settings page prints it in full so you can see exactly what is sent. You can still add a website description, which is passed to the model with every translation. Writing a prompt of your own, and a glossary for locking specific terms, come with Pro.

= Which languages are supported? =

Every language you have configured in TranslatePress. There is no per-language limit in the free version.

= What are the processing modes? =

These apply to translation from the Pages and String Translation screens. **Synchronous** waits for the provider and fills in the translation in the same run.

**Background** is OpenAI-only. It finishes without holding a long request open, and is the default where available.

**Batch** is OpenAI-only too. It sends the job to OpenAI's Batch API for roughly half the price and collects it when ready, usually within the hour, though OpenAI only guarantees a 24-hour window.

Gemini, Google Translate and MyMemory run synchronously only. Translation through the TranslatePress engine is always synchronous, because the visitor is waiting for the page.

= Does it work with page builders? =

Yes. TranslatePress collects text from the page as it is rendered, so it does not matter which builder produced it: Elementor, Bricks, Divi, Beaver Builder, Oxygen, WPBakery or the block editor.

= Can I translate URL slugs? =

Only with TranslatePress's SEO Pack add-on, which is what lets TranslatePress translate slugs at all. With SEO Pack active, a page, product, post or category gets a translated slug as soon as its title (or name) is translated: the slug is made from the translated title, for example "Our Services" translated as "Nuestros servicios" becomes /nuestros-servicios/. No extra translation is requested and no extra cost is added.

Only missing slugs are added. A slug that already has a translation is never changed by a translation job, even by Translate Again from scratch, because nothing redirects an old translated address to a new one and links or search results using it would break. The original-language address keeps working: SEO Pack redirects it to the translated one. You can switch this off under Settings > Translation > URL slugs. After slugs are added, purge your page cache so visitors see the new addresses. With Pro you can also regenerate existing slugs from the translated titles on purpose; the old translated addresses are not redirected, so do that only when you accept that.

= Can I translate from a chat with Claude or ChatGPT? =

Yes, with Pro. Pro includes an MCP server: connect your site once to Claude or ChatGPT, then ask the assistant to translate your strings, or to read a translated page and correct the strings you point out. It runs inside the subscription you already have, so there is no API key and no per-token charge, and the result is saved into TranslatePress. The free version does not include MCP.

= Can I see what was translated? =

Yes. The History screen shows every past translation from the Pages and String Translation screens: what was sent, what came back, the status of each job and what it cost. The Logs tab in Settings carries the technical detail. Translations made through the TranslatePress engine also appear in TranslatePress's own machine translation log.

= How are translations queued? =

Pressing Translate only adds your pages, products or categories to the queue and returns at once, so you can queue hundreds in one go and close the window. WP-Cron then prepares each one in the background, sends it to your chosen engine and collects the result, so long pages do not time out. Cron health is shown on the dashboard. If your host blocks WP-Cron, enable **Manual Check Responses** in Settings > Advanced to get a button that processes the queue on demand. With LATW Cloud the cron only prepares the pages; LATW Cloud does the translating. If WP-Cron is not running, the pages you queue are still prepared while an AI Translator screen is open.

= What happens to my translations if I delete the plugin? =

They stay. Translations are stored in TranslatePress's own tables and belong to your site. Deleting the plugin removes its own queue table, settings and logs, and never touches TranslatePress's data.

= What happens when my Pro license expires? =

The version you have keeps working, but you stop receiving updates until you renew. The free version continues working regardless, with no licence at all.

== Screenshots ==

1. The Pages screen: every page with its status in each language and the number of strings still untranslated. Tick the languages and click Translate; the job runs in the background.
2. Blog posts on the same screen. Two posts already translated into Polish, German and French, two still waiting.
3. Use it as TranslatePress's own engine: pick LATW AI Translation under TranslatePress > Settings > Automatic Translation, and new text is translated as visitors open pages.
4. Translate with AI in the TranslatePress visual editor: one click fills in the translation, you check it and save.
5. The result on the front end: a blog post translated into French by GPT-6 Luna, served by TranslatePress.
6. Translation history: the model, tokens and actual cost of every job. A blog post cost about $0.0002 per language with GPT-6 Luna.
7. String Translation: the interface strings of your theme and plugins (gettext), filtered by domain and translated in batches.
8. Pick your engine. The free version includes LATW Cloud, OpenAI, Google Gemini, Google Translate and MyMemory. Pro adds Claude, DeepL and your own model.

== Changelog ==

= 1.4.2 =
* **New: filter and sort the Pages screen.** The list has two new filters: **Language** (only the pages that still need that language) and **Translation state** (Not translated yet, or Outdated). Click the Title or Last Modified heading to sort the list; click again to reverse it. With a language chosen, only that language is ticked in every row. With Pro, the same filters feed "Select all pages that match the filters", which queues every match, not only the rows on screen.
* Improvement: the String and Domain columns of the String Translation screen can be sorted

= 1.4.0 =
* **New: translated URL slugs.** When TranslatePress SEO Pack is active, pages, products, posts and categories get a URL slug made from their translated title as soon as they are translated. URLs that already have a translation are never changed, and the original URL keeps working. Switch it off under Settings > Translation > URL slugs.
* **New: Media translation screen.** A new **Media** screen lists your Media Library images with their alt text, caption and how many products, posts and pages use them, and shows for each language how many of an image's texts are translated. Filter and sort the list, preview every text of an image, and translate many images in one go: a text shared by several images, such as one alt text on a whole product range, is translated once. Only texts TranslatePress has collected are translated; it collects alt texts only with its SEO Pack add-on.
* Improvement: queueing many pages, products or categories at once no longer needs the browser window to stay open — LATW prepares them in the background, and the queue shows them as waiting to be prepared
* Improvement: Preview strings on the Pages and Taxonomy Translation screens now shows the page's translated URL slug, or the slug a translation would add
* Improvement: the translation screens look the same above the table: the search sits in the row with the filters, and every screen, String Translation included, shows the legend of translation states below the toolbar
* Improvement: bulk actions work the same on every translation screen: Translate Selected opens a window that asks what to translate (missing translations only or one of the Translate again choices), and on the Taxonomy Translation screen whether to include subcategories, which now also covers subcategories not shown on the current page
* Fix: the Pages, Taxonomy Translation and String Translation screens now update a translation's status by themselves while it is in progress and when it finishes, without reloading the page
* Fix: the Taxonomy Translation and String Translation screens and the Translate Again window on the Pages screen remember the translation mode you chose last, instead of going back to the first one after every reload
* Fix: times on the History screen and the log are shown in your site's time zone, and the "Last Modified" time on the Pages screen is no longer shifted by your time zone offset
* Fix: cancelling a translation that was already being sent to the AI no longer lets it finish and save anyway. Its answer is now thrown away, and the message says the AI may still charge for it
* Fix: Preview strings and the String Translation list showed `&amp;` in place of "&" in texts such as "Audio & Radio"
* Fix: with WooCommerce, filtering the Taxonomy Translation screen to product categories added an empty column that squeezed category names until they broke mid-word
* Fix: the message shown after queueing on the Taxonomy Translation screen can be closed, as on the other screens

= 1.3.1 =
* **New: Preview strings on the Pages and Taxonomy Translation screens.** A button next to the languages of every page and term shows each string with its translation and who made it: not translated, translated automatically, translated with LATW or translated by hand. Pick a translation mode and it shows which strings would be sent and why the others would be kept, before you send anything.

= 1.3.0 =
* **New: Taxonomy Translation screen.** Translate WooCommerce product categories, tags, product attributes, blog categories and custom taxonomies individually or in bulk from a dedicated **Taxonomy Translation** screen. Each job translates the term's name, upper description, theme lower descriptions (including Flatsome category blocks), category images and SEO metadata without pulling in unrelated product-grid or sidebar strings. Supports missing-only mode and Translate Again (including keeping LATW translations and hand corrections), hierarchical subcategory selection, 20–200 items per page and "Select all matching terms".
* **New: SEO metadata translation.** Settings > Translation > SEO Metadata translates rendered SEO titles, meta descriptions and Open Graph / Twitter tags (Rank Math, Yoast SEO, AIOSEO, SEOPress and WordPress defaults) automatically with Pages and Taxonomy Translation jobs. Enabled by default when the TranslatePress SEO Pack add-on is active. Slugs are never changed automatically.
* **Improvement: exclude URLs and timestamps from String Translation.** Raw image/file URLs, generated timestamps, numeric dates and strings without letters are hidden from Page strings and skipped in bulk selection by default; tick "Show URLs & timestamps" in the filter bar whenever you want to inspect them.
* Fix: searching or changing items per page on the String Translation screen while Status was set to "All" reset the status filter back to "Missing any target".

= 1.2.4 =
* **New: Translate Again can keep the translations made with LATW.** A third choice, "Machine translations, except those made with LATW", replaces translations from other engines and fills in what is missing, but leaves every string LATW has already translated as it is — including text a product shares with other products. Nothing is paid for twice and finished translations stop changing. On the Pages screen and the String Translation screen.
* **New: leave image texts out of page translations.** Settings > Translation > Image Texts translates pages without their images' alt texts, captions and titles, for example while you are still replacing images. Translate them later from the String Translation screen with "Appears in: Images".
* Improvement: the Translate Again window shows 20, 50, 100 or 200 pages at a time. With Pro, pages you select stay selected when you move to another page of the list or search, "Select all matching pages" selects every match at once, and a large selection is queued in steps instead of one long request.
* Improvement: when pages that share the same text are translated at the same time, the shared text is sent to the AI model once instead of once per page.

= 1.2.3 =
* **New: translate the sidebar, menus, header and footer.** Text shared by the whole site is never part of a page's translation on the Pages screen. The String Translation screen can now show exactly that text ("Appears in: Sidebar, menus, header, footer"), and "Select all strings that match the filters" queues all of it at once, not only the rows on the current page.
* **New: Translate Again on the String Translation screen.** Translate selected strings again, replacing only their machine translations and keeping your hand corrections, or replacing everything from scratch: the same choice as on the Pages screen.
* **New: image texts are translated with the page.** Translating a page or product on the Pages screen now also translates the alt texts, captions and titles of its images — the featured image, the WooCommerce gallery and the images in its content — and the String Translation screen can show only image texts ("Appears in: Images"). Only text TranslatePress has collected can be translated, and TranslatePress collects alt texts only with its SEO Pack add-on.
* Improvement: WooCommerce short descriptions are still translated together with the product, but the plugin no longer changes the HTML of product pages to do it. An edited short description is picked up like the rest of the page: once the product has been opened in a translated language.

= 1.2.2 =
* **Improvement: better context for sentences split by bold text or links.** Page translations and on-the-fly automatic translation no longer tell the AI model that every string is an unrelated interface label. Page jobs also order strings in reading order so fragments of the same sentence sit next to each other, keeping grammar and phrasing consistent across inline formatting at no extra token cost.

= 1.2.1 =
* Fix: translating a WooCommerce product from the Pages screen or through LATW Cloud left its short description untranslated; only the title and the main description were sent. The short description is now translated with the rest of the product, and again after you edit it.

= 1.2.0 =
* **New: Translate Again can keep your hand corrections.** Translate Again on the Pages screen now asks what to replace: only the machine translations — whichever engine made them, including TranslatePress's own — or everything from scratch. Keeping your hand corrections is the default.
* New: with LATW AI Translation for TranslatePress Pro 1.2.0, an assistant connected over MCP can correct the translation of individual strings, not only fill in missing ones. A string you corrected by hand is replaced only after you confirm, and the assistant's correction is kept like one of yours.
* Fix: Request in History showed only the page's text, not the prompt sent to the AI model, for every job translated synchronously: always with Gemini, and with OpenAI when Processing is set to "Synchronous (wait for result)". It now shows the whole prompt.

= 1.1.2 =
* Fix: with MyMemory and no contact email, AI Translation picked as the engine under TranslatePress > Settings > Automatic Translation translated nothing, and the Translate with AI button in the TranslatePress editor did not work either. MyMemory needs no key, and both now translate with the email left empty.

= 1.1.1 =
* Fix: after pressing "Check Responses", the WP-Cron Health card on the Dashboard said "Cron is working correctly" even when WP-Cron was not running at all. A manual check no longer counts as a cron run, and the card now shows "Waiting for WP-Cron to run" until WP-Cron really runs, and "WP-Cron is not running on this site" when it does not.
* New: when WP-Cron is not running on the site — for example with DISABLE_WP_CRON and no server cron job, or on WordPress Playground — a notice at the top of every AI Translator screen says so, with a "Process queue now" button that sends queued translations and collects the finished ones. It works without turning on Manual Check Responses, and shows only when WP-Cron is really not running, not when it is just a moment late.

= 1.1.0 =
* **New: redesigned admin.** Every AI Translator screen has a new look.
* **Improvement: newest AI models.** Each model family now offers only its newest model: GPT-6 Luna and Gemini 3.5 Flash Lite here, and in Pro GPT-6.2 Astra, GPT-6.2 Sol, GPT-6.1 Terra, Claude Opus 5.5, Sonnet 5.5 and Haiku 5.5 and Gemini 3.8 Flash. GPT-5.x models (GPT-5.5, GPT-5.4 mini, GPT-5.4 nano) move to GPT-6: nano to GPT-6 Luna, mini to GPT-6.1 Terra, the others to GPT-6.2 Sol. GPT-6 Luna is the new default. If you had an older model selected, it switches automatically to the newest model of the same family.

= 1.0.1 =
* **New: Translate Again.** The Pages screen's "Update Translations" button is now "Translate Again": it translates a finished page again from scratch in the languages you pick and replaces every translation it has, including the ones you corrected by hand. Translate on the list still fills in only what is missing.
* Fix: "Translate again" in LATW Cloud estimated 0 words for a page that was already translated and translated nothing. It now translates the whole page or text domain from scratch

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.4.0 =
When TranslatePress SEO Pack is active, translating a page or category now also adds a translated URL slug if it has none, made from the translated title. Existing translated slugs are never changed. Turn it off under Settings > Translation > URL slugs; purge your page cache after slugs are added. Also adds a Media screen for translating the texts of your Media Library images in bulk. Translate buttons now only add the pages to the queue and return at once; LATW prepares them in the background, so WP-Cron needs to be running (or use Process queue now). On the Taxonomy Translation and String Translation screens, Translate again is now chosen in the window Translate Selected opens, and the languages to redo are the ones ticked in the rows.

= 1.3.1 =
Adds Preview strings on the Pages and Taxonomy Translation screens: see every string, its translation and who made it, and what a translation would send, before you send it. Nothing changes for translations already on your site.

= 1.3.0 =
Adds a dedicated Taxonomy Translation screen (WooCommerce product categories, tags, attributes and custom taxonomies), automatic SEO metadata translation when TranslatePress SEO Pack is active, noise filtering for URLs and timestamps in String Translation, and a fix for the "All" status filter on search.

= 1.2.4 =
Translate Again gets a third choice that keeps the translations LATW already made. It becomes available a few minutes after updating, once the plugin has read its earlier translations.

= 1.2.3 =
Page translations now include the alt texts, captions and titles of the page's images. A page that showed as fully translated may now show a few strings left: its image texts. Translate it once more to fill them in.

= 1.2.0 =
Translate Again on the Pages screen now keeps translations you corrected by hand unless you choose "Everything, from scratch" in its window.

= 1.1.1 =
If WP-Cron does not run on your site, AI Translator now tells you so and gives you a "Process queue now" button on every screen. Nothing to do.

= 1.0.1 =
"Update Translations" on the Pages screen is now "Translate Again" and translates the whole page from scratch, replacing translations you corrected by hand. To translate only new text, use Translate on the Pages list.

= 1.0.0 =
First release.
