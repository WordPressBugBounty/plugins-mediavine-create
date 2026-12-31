=== Create ===
Contributors: mischiefmarmot
Donate link: https://create.studio
Tags: recipe, recipe card, how to, schema, nutrition
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.4.3
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Complete tool for creating and publishing recipes and other schema types on your site.

== Description ==

= Recipes, guides, and lists — for creators who care about their craft. =

Create gives you everything you need to publish recipes, how-to guides, and lists — with correct Schema.org markup, fast page loads, and an editor that stays out of your way. Whether you're sharing recipes, DIY tutorials, travel guides, crochet patterns, game walkthroughs, or curated round-ups, Create handles the structured content so you can focus on creating.

**One plugin. Three card types. Full schema support.**

* **Recipes** — Granular ingredient editing, nutrition facts (with automatic calculation on Free+ and paid plans), video embeds, and built-in importers for 10+ recipe plugins
* **How-to guides** — Step-by-step instructions with materials lists, photos, and video for any kind of tutorial or guide
* **Lists and round-ups** — Showcase links, images, and products with drag-and-drop ordering and bulk import (Pro Lists)

= New Independent Ownership =
In mid-2025, Create was [purchased](https://create.studio/hello) from Mediavine by John-Michael, one of the plugin's founding developers. Create is now fully independent and continues to be actively developed at [Create Studio](https://create.studio).

= Why Create? =

**Fast by default** — Lightweight JavaScript and optimized bundling so your cards don't slow down your pages

**SEO built in** — Recipe, HowTo, and ItemList JSON-LD generated automatically with one-click schema validation

**Looks like your site** — Seven card themes that inherit your fonts and colors, including Editorial and Modern Elegant

**Ad-ready themes** — Optimized card layouts with configurable ad slot placements

**Gutenberg and Classic Editor** — Full block editor support with live preview, plus shortcode fallback

**Built-in importers** — Switch from WP Recipe Maker, Tasty, EasyRecipe, and 9 other plugins without a separate download

**Nutrition calculator** — Automatic nutrition data powered by [API Ninjas](https://api-ninjas.com/api/nutrition), included free with the Free+ plan

**Modern editor experience** — Keyboard shortcuts throughout the app, simple workflows, and unobtrusive customization options designed for how *you* actually work

= Plans =
Create is free to use, with optional plans through [Create Studio](https://create.studio) that unlock more features. Every new site starts on Free, and you can switch plans at any time from Create > Settings.

* **Free** — Recipe, How-to, and List cards with full schema, manual nutrition, Recommended Products, the Amazon Creators API integration, the built-in importers, and the five standard card themes. Reviews you've already collected keep displaying.
* **Free+ (free, ad-supported)** — Everything in Free, plus automatic nutrition calculation, automatic product and list-item scraping, new reader ratings and reviews, Interactive Mode, Adjustable Servings, and Unit Conversion. Interactive Mode is always on for Recipe and How-to cards on Free+: it opens in a new tab on create.studio, which is the only place Create shows its ads. Your site's own ads and pages are untouched.
* **Basic** — Everything in Free+, without Create ads. Interactive Mode is optional and opens on your own site.
* **Pro Guides** — Everything in Free+, plus Interactive Mode on your own site with no Create ads, Interactive Checklists, review management (edit, respond to, and feature reviews, plus the Featured Review block), the Editorial and Modern Elegant themes, premium Recommended Products display options, and Custom CSS.
* **Pro Lists** — Everything in Free, plus automatic nutrition, scraping, and new reviews; the premium Editorial, Leaderboard, and Ranked list layouts; Bulk List Import; list items that stay in sync with your cards; and Custom CSS. Pro Lists does not include Interactive Mode, Adjustable Servings, or Unit Conversion.
* **Pro Pass** — Every Pro Guides and Pro Lists feature, plus 50% off additional sites.

Eligible sites can try paid features free for 14 days, and earn up to 7 bonus trial days by completing setup steps.

== Installation ==

= Minimum Requirements =

* PHP version 7.4 or greater (tested up to PHP 8.5)
* MySQL version 8.0 or greater
* WordPress version 6.5 or greater

= Automatic Installation =

1. Go to Plugins > Add New
1. Type "Create" in the search field and click "Search Plugins"
1. Click "Install Now" to install and then click "Activate"

= Manual Installation =

1. [Download a copy of the "Create" plugin](https://create.studio/plugin)
1. Upload `mediavine-create.zip` to the `/wp-content/plugins/` directory (using the "Upload Plugin" button or server filesystem access)
1. Activate the plugin through the "Plugins" menu in WordPress

= After Installation =
1. Explore the plugin settings and choose your card style
1. Connect your site to Create Studio (free) from Create > Settings to enable nutrition facts and Recommended Products, then choose Free or Free+ – [Learn more](https://help.create.studio/en/articles/8916417)
1. Use the Guided Setup wizards under Create > Settings to configure card appearance, recipe features, list cards, Jump to Card, and Featured Reviews
1. If you previously used another recipe card plugin, enable the built-in Recipe Importers under Create > Settings > Advanced to begin importing

For more information, please see our [help center](https://help.create.studio).

== Frequently Asked Questions ==

= How much does it cost? =

Create is free for everyone. Recipe, How-to, and List cards, schema, manual nutrition, importers, and plugin updates are free on every plan.

The **Free+** plan is also free: it adds automatic nutrition calculation, link scraping, new reader reviews, Interactive Mode, Adjustable Servings, and Unit Conversion, supported by ads that appear only inside Interactive Mode on create.studio, never on your own site.

The **Basic** plan has everything in Free+ without Create ads, for $5/month or $50/year.

Paid plans (Basic, Pro Guides, Pro Lists, and Pro Pass) are available through [Create Studio](https://create.studio). See "Plans" above for what each includes.

= How do I import my existing recipes? =

Recipe Importers are built into Create. Enable them under Create > Settings > Advanced, then go to Create > Import Recipes to start importing.

= Which recipe card plugins does the importer support? =

* Cookbook
* EasyRecipe
* GetMeCooking Recipe Template
* Meal Planner Pro Recipes
* Purr Recipe Cards
* Simple Recipe Pro
* WP Recipe Maker
* WP Tasty
* WP Ultimate Recipe
* Yummly
* Zip Recipes
* ZipList Recipe Plugin

= How will the cards display? =
Our cards are displayed using WordPress blocks or shortcodes.

This means that if the plugin is disabled, the cards will not display on the front end of your posts. This is typical behavior for most WordPress plugins.

If the plugin is deactivated, no data will be deleted and reactivating the plugin will restore the original card display.

= Will I be able to add nutritional data? =

Yes! Nutritional data is an important part of Schema, which search engines love to have for optimal results.

Nutrition facts can be manually entered for a recipe on any plan once your site is connected to Create Studio (free). They will also transfer over through the importer if the recipe already contains it.

Automatic nutrition calculation with [API Ninjas Nutrition](https://api-ninjas.com/api/nutrition) is included with the free Free+ plan and every paid plan. [Learn more about this feature](https://help.create.studio/en/articles/8914561).

= Where do I report security bugs found in this plugin? =
Please report security bugs found in the source code of the Create plugin through the [Patchstack Vulnerability Disclosure Program](https://patchstack.com/database/vdp/mediavine-create). The Patchstack team will assist you with verification, CVE assignment, and notify the developers of this plugin.

== Screenshots ==

1. Create beautiful recipe cards, how-to guides, and lists — all with full schema support.
2. New! Filters and sorting options to find your cards quickly.
3. New! redesigned recipe editor with granular ingredient editing.
4. New! Drag-and-drop all over the place to rearrange list items, products, and ingredients.
5. Bring your recipes home with (newly) built-in importers for 10+ plugins.
6. New! Searchable settings with intuitive previews for layout and theming options.
7. New! Position and layout options for Recommended Products.
8. New! Bulk import links into list items in seconds.
9. Redesigned reviews section with bulk actions makes spam management a breeze.
10. New! Dashboard, Achievements, and app-wide Keyboard Shortcuts (try confetti!).
11. A published Recipe card in the New Modern Elegant style.
12. A published Recipe card in the New Editorial style.
13. A published List card in the Hero Image style.

== External services ==

Create connects to the following third-party services. No data is sent unless you use the feature that requires it.

**[Create Studio](https://create.studio)**
Create Studio powers nutrition calculation, URL scraping, Interactive Mode/Unit Conversion/Servings Adjustment widgets, dashboard tips and broadcasts, and plan and subscription management. Requests are made when you connect your site or use those features, and may include your site URL, connection token, plugin version, card data, ingredient text, scraped URLs, and account email. Connecting from the plugin creates a Create Studio account for the admin's email if one doesn't exist. On the Free+ plan, Interactive Mode opens on create.studio, where Create Studio shows ads.
[Terms of Use](https://create.studio/legal/terms) — [Privacy Policy](https://create.studio/legal/privacy)

**[API Ninjas Nutrition](https://api-ninjas.com)**
When you calculate nutrition for a recipe, only raw ingredient text is relayed to API Ninjas through Create Studio.
[Terms of Use](https://api-ninjas.com/tos) — [Privacy Policy](https://api-ninjas.com/privacy)

**[Amazon Creators API](https://creatorsapi.amazon.com)**
When you add or refresh an Amazon product, Create contacts Amazon using the Associate credentials you enter in settings. Data sent includes the product ASIN or URL and your Associate tag and Creators API credentials.
[Amazon Associates Program Operating Agreement](https://affiliate-program.amazon.com/help/operating/agreement) — [Privacy Policy](https://www.amazon.com/gp/help/customer/display.html?nodeId=468496)

**[Mediavine video](https://mediavine.com)**
If a card references a Mediavine-hosted video, Create requests that video's metadata (by slug) for JSON-LD, embeds, and imports.
[Privacy Policy](https://www.mediavine.com/privacy-policy/)

== Changelog ==

= 3.4.3 =

**What's fixed**

* **Updating a post:** when you update a post, unpublished changes to its card go live again, if the card is only in that post. I stopped that in 3.4.0 and have now brought it back, so finish your card edits before you update the post
* **Stuck changes:** if you changed a card on 3.4.0, 3.4.1 or 3.4.2 and updated its post afterwards, those changes now go live by themselves. I skip a card when I can't be sure it's ready, like one that's in several posts or that you changed again since. To publish it, open the card and click Save
* **Save button:** clicking Save while autosave is running now puts your latest changes live. If publishing fails, the editor tells you and lets you try again

= 3.4.2 =

**What's new**

* **Import Recipes:** undo a WP Recipe Maker or Tasty Recipes import, for one post or all of them
* **Card summary:** choose which words of a featured review show. The full review stays as it is everywhere else (Pro Pass)

**What's improved**

* **Cards:** a new card added to a post by a writer without Create access stays hidden until someone with access updates the post, and the editor says so. Cards readers can already see stay as they are
* **Import Recipes:** the last screen lists any post or recipe that didn't make it, with the reason, a link and a Try Again button
* **Import Recipes:** videos, photo-only steps and published dates come over, plus categories, cuisines and author names from Tasty Recipes. WP Recipe Maker cards in pages, drafts and scheduled posts are replaced too
* **Card summary:** the editor says which card you're previewing with and how to add a summary to a single post, and the preview no longer waits for slow photos, ads or scripts (Pro Pass)
* **Recipe Index:** ingredients show as picked the moment a reader taps them, the ingredient boxes suggest ones your own recipes use, and Clear all is always beside the number of recipes (Pro Pass)

**What's fixed**

* **Import Recipes:** only the recipe card in a post changes. All your text, other blocks and other cards stay exactly as they were
* **Import Recipes:** every post gets the right recipe, also when you import in parts or two recipes have the same title
* **Import Recipes:** held and spam comment ratings no longer count
* **Recipe Index:** fixed a problem that could stop a tapped ingredient suggestion from being added on iPhones (Pro Pass)
* **Search engines:** Google keeps getting your recipe data when a card sits inside Elementor's Accordion, Tabs or Toggle on a block theme
* **Lists:** when a store won't share a page, bulk import carries on with the rest, and you can try that link again or add the details by hand. Descriptions no longer include bracketed plugin code (Pro Lists and Pro Pass)
* **Lists:** a photo already on your site is used at full size, without adding a second copy

= 3.4.1 =

**What's improved**

* **Ingredients:** the Edit as text button in the new editor now has a label, not just an icon
* Editing a saved product now shows how many cards use it before you save

**What's fixed**

* **Instructions:** in the new editor, a numbered list can start at 1 again (choose Restart at 1 in the first step's menu), and step numbers stay right when you paste, add or delete steps
* **Cards, lists and products:** links to very large pages, files or photos no longer cause a critical error, and the rest of your work still saves
* **Lists:** saving a list no longer removes items whose saved product you deleted
* **Settings:** opening the card summary editor before its preview has loaded no longer crashes the page

**Security**

* **Recipe Index:** the recipe picker and ingredient suggestions in the block editor only use what you've published
* Thanks to Restu Zuhur for reporting the unpublished card edits fixed in 3.4.0

= 3.4.0 =

Clear your page cache after updating, so readers get every change below.

**What's new**

* **Recipe Index:** give readers one page to browse and search all your recipes, or pick the ingredients they have, and add your own hand-picked rows (Pro Pass)
* **Site search:** show matching recipes above your theme's search results, or open your Recipe Index with the reader's search filled in (Pro Pass)
* **Card summary:** show a recipe's or How-To's rating, times, Jump button, sharing and more at the top of your posts. Start from one of six designs, then drag the pieces where you want them (Pro Pass)
* **Printing:** give How-To cards their own print layouts, with pages made for knitting, crochet and sewing patterns, and activities for crafts and classrooms (Pro Guides and Pro Pass)
* **Printing:** pick a print layout for one recipe or How-To in the card editor, and Print opens it without asking readers to choose (Pro Pass)
* **Lists and products:** choose which of a page's photos to use when you add a product link (Free+, Basic, Pro Guides, Pro Lists and Pro Pass), and for each link in a bulk import (Pro Lists and Pro Pass)

**What's improved**

* **Printing:** printouts longer than a page now say which page comes next

**What's fixed**

* **Printing:** Amazon links print as plain text on paper and in saved PDFs, to follow Amazon's affiliate rules. They still work on the print page
* **Servings and units:** amounts shown inside the steps match the ingredient list, and change with it when a reader picks 2x or Metric
* **Cards:** notes or instructions with only a video or image now show
* **Cards:** updating a post no longer publishes changes you made to its card but haven't published yet
* **Lists and products:** lists no longer have a white background, saved product links paste again, Amazon links bring their photo, and adding a product by hand saves again
* **Lists and products:** when you change a list item's photo, the old photo's credit goes away too
* **Printing:** the print layouts bold the whole amount, like "1 tbsp.", and words like "flour" copy correctly from saved PDFs
* **Printing:** recipes and How-Tos no longer print an extra page in Safari
* **Editor and imports:** changes you discard can be undone until you next save, How-To materials and tools edit without errors, Republish includes every card, and Bulk Import's Retry Now works
* **Ratings:** stars stay clickable with SiteGround's optimizer on, and saved setting changes clear your page cache

**Security**

* **Cards:** changes you've saved to a card but not published stay private until you publish them (clear your page cache after updating)

= 3.3.1 =

This update fixes print pages that were missing directions, cut off or blank.

**What's improved**

* **Printing:** Two-column replaces Classic in the Print Picker (Pro Guides and Pro Pass), and any site can go back with Use the classic print page in Print settings
* **Conversions:** refresh a card's conversions when an amount looks wrong, and use more unit spellings, like "tblspn" and "fl. oz" (Free+, Basic, Pro Guides and Pro Pass)

**What's fixed**

* **Printing:** every layout prints the whole recipe, however long, and works with Grow's Print Pass
* **Cards:** video and audio play again, checkbox instructions fit phones better, and converted amounts you set by hand show one unit
* **Editor:** Create's blocks show again with PublishPress Blocks (open the editor once and reload), and synced list items wait until a post is published

**Security**

* Safer image imports, embeds and list tools. Raw iframe code pasted into a post by an Author or Contributor is now removed when they save; YouTube links and embed blocks still work

= 3.3.0 =

The new editor (Beta) is included with Free+, Basic, Pro Guides, Pro Lists and Pro Pass. Turn it on in Settings. Many of these changes came from customer feedback. Thank you!

**What's new in the new editor**

* See what every ingredient converts to in the new Convert & scale table, set an amount yourself, or keep an ingredient out of unit conversion or servings scaling (Free+, Basic, Pro Guides and Pro Pass)
* Edit your card's text as HTML with the </> button, or edit ingredients, materials and tools as plain text
* Turn on the Compact Editor setting for smaller text and tighter spacing, so more of your card fits on screen

**What's improved in the new editor**

* Click into a link to see, edit, copy or remove it, choose how ingredient, material and tool links open, and group or link several instructions at once (linking needs Pro Guides or Pro Pass)

**What's fixed in the new editor**

* Lists, sections and steps now change exactly the lines you pick, and typing ! at the start of a line makes a heading in ingredients and now in instructions too

**What's new everywhere else**

* Choose how ingredients convert with four styles (Home cook, Baker, Precise and Classic volumes) and Fine-tune options, or turn unit conversion or servings adjustment on or off for a single recipe (Free+, Basic, Pro Guides and Pro Pass)
* Print layouts that fit most recipes on one page, in three groups: Quick Prints, Quality Prints and Best as PDF (Two-column on Free+, Basic, Pro Guides, Pro Lists and Pro Pass; the rest on Pro Guides and Pro Pass)
* Let readers switch layouts and turn the photo on or off with the Print Picker, right on the print page (Pro Guides and Pro Pass)
* Brand your printouts with your logo, your name and your colors (Pro Pass)

**What's improved everywhere else**

* Home cook is the new default conversion style, so converted amounts on your existing cards can change: numbers are rounder and spoons under 1 tbsp stay as written. Choose another style any time in Settings
* Unit conversion recognizes more measurements, including sticks of butter, litres, and shorthands like T, t, gal and tbs, and knows the weight of more spices, herbs and baking ingredients

**What's fixed everywhere else**

* Unit conversion now uses the amount readers see, so wrong metric amounts on older cards will change to the right ones. It also weighs ingredients with bold or linked names, keeps working after you edit ingredients, and rounds scaled amounts once, after scaling. Recipe pages stay fast if Create Studio is slow to answer
* Logged-in admins and editors can rate cards again, unless you collect ratings in WordPress comments, and card tools work again on sites that minify JavaScript with WP Rocket
* Printouts keep the servings and units the reader picked. Printing works again for cards in draft posts, ads and pop-ups no longer print over the recipe, the print page's tab shows the published title, and Premium tooltips in Settings are readable again

**Security**

* Create's admin screens only load for users allowed to open them, and Create Studio connection codes are no longer in page source and expire after an hour

= 3.2.1 =

* FIX: How-To and List cards no longer say "recipe" in the card editor's empty title and description boxes

= 3.2.0 =

* FEATURE: A new Basic plan with the same benefits as Free+, but without Create ads; $5/month or $50/year. Includes Interactive Mode, adjustable servings, unit conversion, automatic nutrition, product scraping, new reader reviews, and the new card editor
* FEATURE: Star ratings in WordPress comments (Pro Guides and Pro): readers can now leave ratings in WP post comments, either in the comment form or by tapping the card's stars, which opens a short form that posts it as a comment. Approved rated comments count toward the card's star rating and are output in the card schema
* FEATURE: A new text editor for your cards (Beta) for instructions, supplies, notes, recipe and guide descriptions, and custom fields. In instructions, give steps names and tips, link them to your ingredients, supplies, and products, paste cleanly, and drag steps (or press Alt with the up and down arrows) to reorder them. Turn it on under Settings → "New Editor (Beta)", or toggle to "New" in any section of the card editor. On every plan except Free
* FEATURE: Multiple step display options for your cards (Pro Guides and Pro): step names, tips, and links to your products and supplies can now show on your cards. Under Settings → Appearance, pick how each one looks, like showing an ingredient's amount right in the step, or hide any of them, let tips and the highlight use your theme colors, and choose what follows a step name and the label on the supply line. Works on every card theme
* FEATURE: A continuous card editor (Beta): see the whole Recipe or How-To editor as one page you scroll through, with no sections to open or close or clutter the editor. Choose "Continuous" at the top of the editor or enable it in Settings
* FEATURE: Release notes in Create: a "What's new" button on the Create Dashboard, opened once after each feature update, and a notice elsewhere in wp-admin that links to them
* FEATURE: Limited-time offers from Create Studio can unlock paid features, like the new card editor, on any connected site, with an announcement you can reopen from a notice in wp-admin
* ENHANCEMENT: A 3-step guided setup for comment ratings checks your comment system (WordPress comments are supported; wpDiscuz, Jetpack Comments and Disqus are not yet), explains how comment moderation plays a part, and can copy your existing Create reviews into WP comments. Star-only ratings continue to count and copied comments can be removed later if you want to switch back
* ENHANCEMENT: If a post has two or more cards, the comment form asks "Which recipe/how-to are you rating?" Featured Reviews on a post come from the post's main card
* ENHANCEMENT: The social footer text boxes in Settings use the new, smoother editor, and offer bold, italic and link formatting options
* ENHANCEMENT: Settings → Appearance is now one Card Appearance page: your theme, colors and card display settings sit beside a live preview that stays in view as you configure the look and feel. Hover an option to see it on the sample card before you pick it
* ENHANCEMENT: Featured Reviews now have a better picker in the card editor, and you can now feature a review right from your post's comments or reviews. Comment ratings can be featured too
* ENHANCEMENT: Ready for WordPress 7.2 and PHP 8.6: uploads no longer create extra Create image sizes
* ENHANCEMENT: If Create can't reach Create Studio, wp-admin stays fast: tips, announcements and plan sync pause and retry on their own, and Tools > Site Health shows the connection status. Cards keep working
* ENHANCEMENT: Plan changes made in Create Studio show up on your next admin page load, even on sites where WP-Cron doesn't run
* ENHANCEMENT: A tidier Instructions heading in the card editor: the flaky Optimize button is gone
* ENHANCEMENT: Settings has a What's New list of recently added settings, and new settings are tagged so they're easy to spot
* FIX: The Create sidebar works again in the block editor on WordPress 6.5
* FIX: Pasting instructions no longer creates nested or blank list items
* FIX: The preview in the card editor no longer leaves a large empty gap above the card (only the Circle themes keep room for their round photo)
* FIX: Cards in password-protected posts only accept reviews from readers who have unlocked the post
* SECURITY: Closed a reported vulnerability in how reviews are saved
* SECURITY: Closed a reported vulnerability in the card list screens and card editor
* SECURITY: Several security upgrades dealing with how cards and reviews are searched for, saved, and displayed. Cards that only appear in draft, private or password-protected posts are hidden from visitors


= 3.1.5 =

* FIX: Jump to Recipe and the screen reader skip link now take readers to the card that appears in Google's recipe results, rather than the first card on the post
* FIX: Card previews in Theme settings, list layout settings and the setup wizard no longer flicker as the scrollbar appears and disappears
* FIX: Closed a reported security issue where review text submitted by visitors could run shortcodes when shown in a Featured Review block
* FIX: Closed a reported security issue where a crafted link to the card editor could send unintended requests as a logged-in admin


= 3.1.4 =

* FIX: Round images on Centered and Centered Dark cards no longer overlap the content above the card when your theme changes the card's spacing
* FIX: Cook Mode and other Create Studio features now work on sites where WordPress is installed in a subfolder
* FIX: Reviews and featured reviews for cards that only appear in password-protected or unpublished posts are no longer visible to visitors who can't see those posts


= 3.1.3 =

* ENHANCEMENT: New "When comments are closed" options in Reviews settings let you choose whether reviews still show on posts with comments closed, and whether they appear after the post content or right after the card
* FIX: Ingredients with links no longer split into side-by-side columns when ingredient checkboxes are turned on


= 3.1.2 =

* FIX: Cards in password-protected posts are no longer visible to visitors who haven't entered the password, including in the page's recipe schema and the card's print page
* SECURITY: Fixed a reported issue where rendering a Create card could let other plugins on the same page, such as page builders, save unsafe scripts

= 3.1.1 =

* FIX: Hero list item titles no longer overlap or clip when they wrap onto multiple lines on mobile
* FIX: Bulk Import for Lists now works correctly in the Post Editor, rather than just the standalone Create editor

= 3.1.0 =

* FEATURE: A new Reviews settings panel with a live preview lets you choose how readers leave feedback: ratings with reviews, or ratings only
* ENHANCEMENT: Leaderboard, Ranked, Countdown and Editorial lists can now hide their rank numbers, site-wide or per list
* ENHANCEMENT: Social Footer content now has a rich-text editor, so you can add links such as a book promotion
* FIX: Links and formatting in Social Footer content are no longer removed when you save
* FIX: Changing plans now clears page caches from BigScoots, Bluehost, Nginx Helper, Breeze, Cloudflare and other page caches, so readers see Interactive Mode and other plan features right away
* FIX: "Read More" buttons and images on list cards now always show and link to each item, even when caching or optimization plugins delay Create's scripts
* FIX: Republishing cards now removes old, unused image sizes Create had stored for them, including every stored image once a card's images are removed


= 3.0.0 =

* FEATURE: A new plan lineup — Free, Free+, Pro Guides, Pro Lists, and Pro Pass — with features unlocking per plan
* FEATURE: Free+, a new free plan supported by ads shown only inside Interactive Mode on create.studio, includes automatic nutrition, scraping, reader reviews, Interactive Mode, Adjustable Servings, and Unit Conversion
* FEATURE: Connect to Create Studio without leaving WordPress — Create sets up your Create Studio account in the background
* FEATURE: Guided Setup wizards walk you through configuring card appearance, recipe features, list cards, list syncing, Jump to Card, and Featured Reviews
* FEATURE: Three new Premium List layouts: Editorial, Leaderboard, and Ranked
* FEATURE: Choose a site-wide default list layout, with a per-list override, plus a Photo Ratio setting for lists
* FEATURE: List items linked to your own cards can now stay in sync with the source card's title and image, with a per-item toggle and a bulk catch-up wizard
* FEATURE: Featured Reviews can place themselves automatically in your posts and link readers down to the card, managed from a redesigned settings panel
* FEATURE: Pick exactly which card types use Interactive Mode (Pro Guides and Pro Pass)
* ENHANCEMENT: The theme picker is redesigned around a live sample card, so you can see a theme on a real card before applying it
* ENHANCEMENT: The Jump to Card setup wizard includes the "Show Jump Button On" card type control, and a featured review's jump link follows it
* ENHANCEMENT: Every plan can select list items and preview bulk actions; acting on them still requires Pro Lists or Pro Pass
* ENHANCEMENT: Plan badges now show "Included" on features your plan already covers instead of a generic premium label
* ENHANCEMENT: If a payment fails, Create shows a heads-up during the grace period with a link straight to billing, so you can update your card before losing access
* ENHANCEMENT: Plan changes show up on Create's screens right away instead of after a second reload
* ENHANCEMENT: "Jump to Recipe" is now called "Jump to Card" everywhere, since it works on every card type
* CHANGE: Automatic nutrition calculation and product/list-item scraping now require Free+ or a paid plan
* CHANGE: Collecting new reviews now requires Free+ or a paid plan; reviews you've already collected continue to display, along with their schema
* FIX: Clearing a Prep, Cook, or Additional time field now saves the cleared value and recalculates Total Time
* FIX: Aggressive Button Styles only restyle Create's own buttons, so third-party buttons inside cards (such as a video player's close button) are left alone
* FIX: Editorial-style cards no longer lose their colors to white theme values
* FIX: A premium theme your plan doesn't include no longer shows as "Active" in the theme picker
* FIX: More of the reader-facing card text is translatable
* FIX: Images added from a URL without a file extension no longer overwrite each other in the Media Library, and are saved with their real file type
* FIX: The list editor preview and admin navigation no longer crash on incomplete data
* FIX: Recipe cards no longer jump or rearrange after Jump to Card on tablets and laptop resolutions; the card now shows its final layout from the start
* FIX: The review form now stays on top of sticky ads and floating video players, so taps on Submit Review no longer land on an ad, and the form is more compact on short screens
* FIX: With Enhanced Search on, searching several words (like "brown sugar chocolate chips") now finds posts containing all of them anywhere in the post or its card, instead of only the exact phrase, and searches run several times faster
* ENHANCEMENT: Create now supports PHP 8.5, and the notice shown when a required PHP extension is missing names the PHP version, SAPI, and php.ini in use so your host can fix the right runtime
* SECURITY: Tightened output escaping in block rendering, images, video embeds, and premium list item links


= 2.7.0 =

* FEATURE: New "Show Jump Button On" setting under Reader Experience lets you show the Jump to Recipe button on Recipes and How-Tos, Recipes Only, or How-Tos Only
* FIX: List cards no longer include a star rating in their schema, which stops invalid structured data warnings in Google Search Console when custom layouts add star ratings
* FIX: The print view no longer shows a console error on load, and the print dialog now opens after the page (including images) has finished loading


= 2.6.6 =

* FIX: Total Time on Recipe and How-To cards now correctly includes every time field (Prep, Cook, Additional), including on cards that were saved with a wrong total
* ENHANCEMENT: Instruction steps grouped under headings now appear as named sections in recipe schema, which helps search engines understand multi-part recipes
* FIX: Cards no longer output an empty star rating in their schema after the last review is deleted, which stops Google Search Console Review snippet errors
* FIX: Card images display properly on sites using offload plugins (such as Cloudflare R2) that change image URLs but don't update responsive image sizes


= 2.6.5 =

* FEATURE: List Bulk Import now lets you choose which scraped descriptions to import (thanks for the idea, Kat!)
* FIX: List Bulk Import no longer stops partway through when a site limits requests, can import Amazon links, and handles links to your own posts correctly
* FIX: Create Cards have stronger protection against other plugins/themes displaying Create CPT in feeds.
* FIX: Card images no longer appear broken on sites that offload media to a CDN or cloud storage after publishing.
* FIX: Recipe and How-To print pages without canonical posts are kept out of search engine results, even when an SEO plugin is active
* FIX: Create admin pages load again when another plugin or theme adds an admin menu link without a destination


= 2.6.4 =

* FIX: The hands-free toggle is back on recipe cards for sites that don't have Interactive Mode on
* FIX: The image insert menu in the Instructions editor now opens in front of the card editor when you edit a card from the post editor


= 2.6.3 =

* FIX: Cards using the Editorial style with a very light secondary color no longer have light-on-white visibility issues
* FIX: Custom post types enabled under Settings → Card Types are searchable again when adding items to a list
* FIX: Filtering and paginating reviews now behaves more smoothly
* FIX: Hero-layout list items without an image no longer overlap the item above them
* FIX: Clears potential PHP notices on newer PHP versions
* ENHANCEMENT: Tested and confirmed compatible with WordPress 7.1


= 2.6.2 =

* FIX: Fixes an issue that prevented card JavaScript from loading properly on some theme configurations, including not being able to rate cards
* FIX: Long ingredient and material groups in the detail editor no longer get cut off by the next group
* FIX: Adding a card to a post with Save & Insert no longer leaves the block showing "This block has encountered an error and cannot be previewed" in the editor, and posts already affected recover the next time you open them
* FIX: Cards' star averages update immediately after leaving a review instead of needing a page refresh
* FIX: Reviews are now reachable on posts that don't have any comments yet
* FIX: Pages with more than one card no longer open a print tab for every card when you click Print
* FIX: The editor no longer warns that "saving could overwrite the original card" unless card data is actually damaged
* SECURITY: Strengthens Create Studio's encrypted connection


= 2.6.1 =

* SECURITY: Reviews can no longer be edited by anyone other than the reader who left them

= 2.6.0 =

* FEATURE: New importer for recipes created with the GetMeCooking Recipe Template plugin, bringing over ingredients, instructions, times, servings, categories, and photos
* ENHANCEMENT: Post editor screens now load a much smaller Create bundle, so Gutenberg and the Classic Editor open faster
* FIX: List cards no longer show grainy or blurry images when the layout's Photo Ratio crop hasn't been generated for an image yet
* FIX: The ingredient group collapse toggle keeps its own styling when Aggressive Button Styles are turned on
* FIX: Review replies now show a clear message when loading or posting a reply fails, your reply text is kept if it doesn't go through, and your name and email prefill from your last reply
* FIX: Imported recipes with no rating no longer save an invalid rating value
* FIX: Edits to list items in the editor are no longer overwritten while you type
* FIX: The EasyRecipe importer no longer fails with a fatal error when reading recipes out of your posts
* FIX: Your plan, trial countdown, and unlocked features now update as soon as you connect, upgrade, or earn bonus trial days — no page refresh needed
* FIX: The Enable Checklists setting now appears under Reader Experience, where it belongs, instead of being hidden on new installs
* FIX: The bonus trial days checklist button no longer occasionally fails to appear
* FIX: URL scraping now works during a free trial instead of showing an upgrade prompt, and that prompt links to the correct plan
* FIX: Premium card themes are gated consistently everywhere — the theme picker, the preview banner, and the rendered card can no longer disagree about which theme your plan includes


= 2.5.5 =

* FIX: Create no longer defines generically named functions like collect() in the global namespace, so it can't conflict with other plugins or themes that define their own


= 2.5.4 =

This release is the result of a full security and code-quality audit of the plugin.

* SECURITY: Fixed two reported SQL injection vulnerabilities (CVE-2026-13200, CVE-2026-13191)
* SECURITY: Fixed reported REST API authorization issues that let an anonymous visitor read an unpublished card or duplicate a card (CVE-2026-16992). Thanks to Pedro Pinho for the report
* SECURITY: Unpublished cards are no longer served by the print, structured data, or featured review endpoints, and requesting a card can no longer cause it to be published
* SECURITY: Hardened the plugin throughout following a full internal security audit. REST API permission checks, input sanitization and output escaping, credential handling, scraper/importer safety, removed PHP dependencies, and updated JavaScript dependencies
* FIX: Reviews pagination and product/supplies ordering work correctly again (long-standing bugs)
* FIX: Image imports now process reliably in the background via WP-Cron
* FIX: Instruction images show in editor preview when switching between cards with identical number of images in instructions
* FIX: Editorial theme spacing corrected for ingredient group headings and double-digit step numbers, and list item description spacing is no longer easily overridden by themes
* FIX: Interactive checklist group headers stay in sync when collapsing and expanding ingredient and instruction groups
* FIX: Emoji, accented, and non-Latin characters in recipe steps are preserved in structured data, and incomplete video data is no longer added to schema
* FIX: Recipes imported with times written like 0:25 now import as hours and minutes instead of days and hours
* FIX: Deleting a list fully removes its item relationships, and saving a list with no items no longer causes an error on PHP 8
* FIX: Numbers reappear on numbered lists when a page has no main heading
* ENHANCEMENT: Admin fonts are now bundled with the plugin, Settings screen no longer embeds a create.studio iframe; meaning fewer third-party requests, with all remaining external services disclosed in this readme
* ENHANCEMENT: Amazon product scraping now uses only the Creators API; legacy PA-API settings, the PA-API SDK, and unused external dependencies have been removed
* ENHANCEMENT: Removed large amounts of legacy and unused code (old analytics tracker, expired migrations, redundant logging), and the plugin package no longer ships source maps, reducing the install size


= 2.5.3 =

* FEATURE: Add images and GIFs by pasting a URL directly into image pickers (main card, Pinterest, and list-item images) and the Instructions/Notes editors
* ENHANCEMENT: Settings now show a Save button and confirmation toasts so you can see when your changes are saved
* ENHANCEMENT: Collapse the settings sidebar for more room while editing your cards
* IMPROVEMENT: List cards now output cleaner, more complete ItemList structured data that better follows Google and schema.org guidance
* FIX: Star ratings now use a valid accessibility role, resolving a PageSpeed Insights accessibility warning
* FIX: A scraped description now appears right away when adding a list item by URL, instead of only after saving and reloading
* FIX: Create no longer floods server error logs with debug messages on every card render (for Pro users with Unit Conversion enabled)


= 2.5.2 =

* FIX: Images imported by Create (list-item and product thumbnails) now generate proper metadata in the Media Library, so image optimizers like Imagify and WordPress thumbnail sizes work correctly.


= 2.5.1 =

* FIX: In the User Reviews page, the "Search for a card" dropdown now appears under the search box so you can actually pick a card to filter by
* FIX: Resolved a "translation loading was triggered too early" notice (WordPress 6.7+) by deferring recipe-importer translations until after init


= 2.5.0 =

* FEATURE: Insert fractions (½, ⅓, ¼…) and the degree symbol directly into ingredient fields, just like you already can in instructions
* FIX: Recipe cards no longer grow and push content down as they scroll into view on mobile, reducing CLS potential
* FIX: You can type "?" in the post editor again after inserting a recipe card
* FIX: Dropdown fields in the card editor (Diet, Author, Cuisine, etc.) now match the height of the text-input fields (fixed after WP ui update increased base input size)


= 2.4.7 =

* FIX: In the List editor, URLs that can't be scraped can now be added manually again; use "Add it anyway" to insert the link and fill in the title, image, and details yourself


= 2.4.6 =

* ENHANCEMENT: Typing a new value into a card-editor taxonomy dropdown (Author, Cuisine, Category, etc.) now creates the term and saves reliably
* FIX: Hero lists with photo ratios keep the Pinterest pin button and item titles visible, including on narrow viewports
* FIX: Searching reviews in the admin now matches by card title
* FIX: Cleared PHP 8.2+ deprecation notices in recipe-step JSON-LD parsing
* IMPROVEMENT: Confirmed compatibility with WordPress 7.0
* SECURITY: Routine update of bundled JavaScript dependencies


= 2.4.5 =

* FIX: Recipe importer verify screen no longer appears blank due to a React conflict between the importer and editor bundles
* FIX: Create Studio widget styles (Interactive Mode toolbar, Servings Adjustments, Unit Conversion) are no longer stripped on live sites by WP Rocket Remove Unused CSS or LiteSpeed Unused CSS optimizers


= 2.4.4 =

* FIX: Create Studio widget buttons (Interactive Mode, Servings Adjustments, and Unit Conversion) no longer have their colors overridden when the Aggressive Buttons option is enabled
* FIX: List items with only a title and description once again render as inline section dividers in lists instead of showing empty image placeholders and breaking the numbering sequence
* FIX: Card color customizations are preserved when Remove-Unused-CSS optimizers like WP Rocket RUCSS and Autoptimize are active


= 2.4.3 =

* FIX: The editor no longer crashes on existing recipes when another plugin returns malformed supplies, ingredients, or products data; affected cards now show an inline notice and auto-report the issue
* FIX: Prevents third-party SEO and redirect plugins (Yoast SEO Premium, Redirection, 301 Redirects) from intercepting Create's REST endpoints and breaking the editor
* FIX: Photo credit and alt text are now preserved when scraping a URL into a list item
* FIX: Disconnected sites no longer hit a PHP warning when pasting a non-Amazon product URL; scraping UI is now hidden until you connect to Create Studio
* FIX: Author, Category, Cuisine, and other taxonomy dropdowns now appear in front of the card editor when opened from a Gutenberg block, instead of being hidden behind it


= 2.4.2 =

* FIX: The Bulk Link Import Wizard and list Bulk Edit modal now appear above the editor overlay when opened from the Gutenberg block editor, instead of being hidden behind it (Premium)


= 2.4.1 =

* ENHANCEMENT: Added a "Sync subscription" button to the Create Studio settings for free-tier users, giving you a self-serve way to refresh your subscription state if it becomes stale
* FIX: Resolved an error when saving Amazon product relations on sites configured with the new Amazon Creators API
* FIX: The Button Text dropdown inside list items is no longer clipped by the editor pane and now display the full list of options


= 2.4.0 =

* FEATURE: Amazon Creators API integration — replaces the legacy PA-API ahead of Amazon's April 30, 2026 deprecation, with clearer, actionable error messages when credentials or product requests fail
* FIX: Recipe and how-to editors now also have fixed-height, independently-scrolling panes, matching the list editor
* FIX: Sticky section headers in the recipe, how-to, and list editors no longer hide behind the control bar

= 2.3.0 =

* FEATURE: Ad Provider setting — choose whether Mediavine ad slot markup appears in your cards, or disable it for non-Mediavine ad setups
* FEATURE: Redesigned list editor with permanent search panel, inline/top/bottom placement controls, and direct URL scraping
* FEATURE: Sticky formatting toolbar in recipe and how-to editors — no more scrolling up to access bold, links, and headings
* ENHANCEMENT: Copy-to-clipboard button on error details so you can easily share issues with support
* FIX: Resolve editor crashes related to Slate selection sync, importer page rendering, and card preview errors
* FIX: Eliminate layout reflow triggered by card size detection, improving PageSpeed scores


= 2.2.0 =

* FEATURE: Try Pro free for 14 days — unlock premium features like servings adjustment, unit conversion, checklists, and interactive mode
* FEATURE: Earn up to 7 bonus trial days by completing onboarding steps
* FIX: Prevent caching plugins from serving stale REST API responses when editing Create cards
* FIX: Default list button text now uses first option from Button Action Defaults setting instead of hardcoded value
* FIX: Category and Cuisine fields in the editor now display names instead of IDs
* FIX: Amazon link scraping now shows specific error messages with actionable links instead of generic errors

= 2.1.2 =

* FIX: Photo credits are now correctly attributed with bulk list item imports (Premium)

= 2.1.1 =

* ENHANCEMENT: Add aggressive CSS settings for widget and nutrition styles with theme override protection
* FIX: Fix reviews filtering error when relationships are undefined

= 2.1.0 =

* FEATURE: Add video shortcode support and per-card video position controls
* FIX: Fix Create editor crashing in TinyMCE/Classic Editor
* FIX: Duplicating a card from a collection view now succeeds

= 2.0.14 =

* FIX: Card editor keyboard shortcut (Cmd+S) now properly publishes changes
* FIX: Multiple theme display fixes for Centered Dark, Square, and Modern layouts
* ENHANCEMENT: Now choose sections for the Checklists feature (ingredients, instructions) (Premium)

= 2.0.13 =

* FIX: Images no longer appear extended vertically in some situations

= 2.0.0 =

* FEATURE: New Dashboard page with stats, tips & announcements, setup checklist, and achievements
* FEATURE: Granular Ingredient Editing (quantity, unit, item, note, and links)
* FEATURE: Redesigned Settings with search, logical grouping, collapsible sections, and new theme selector
* FEATURE: Welcome page showcasing all new 2.0 features with interactive demos
* FEATURE: Ad slot settings for list card ad placements
* FEATURE: Create Studio connection for site registration, Premium features, and multi-user verification
* FEATURE: [Interactive Mode](https://create.studio/#interactive-mode) (Premium)
* FEATURE: Review Responses (Premium)
* FEATURE: Adjustable Servings (Premium – Enable in settings)
* FEATURE: Unit Conversion (Premium – Enable in settings)
* FEATURE: New Featured Review block (Premium)
* FEATURE: New **Editorial** card theme option (Premium)
* FEATURE: New **Modern Elegant** card theme option (Premium)
* FEATURE: Interactive Checklists — readers can check off ingredients and steps as they cook (Premium)
* FEATURE: Products in Lists — add products as list items for affiliate placements (Premium)
* FEATURE: Bulk List Item Import — paste URLs to import them all as list items (Premium)
* SETTING: Custom ad slots for list cards
* SETTING: Preview themes live before choosing one using the new Theme Selector
* SETTING: Preview Interactive Mode in the settings using one of your own cards
* SETTING: Recommended Products title, format, and position (Premium)
* SETTING: Custom CSS for Create cards (Premium)
* ENHANCEMENT: Improve text contrast in all card themes to meet WCAG standards
* ENHANCEMENT: Rebrand Pro features to Premium with three-tier subscription model
* ENHANCEMENT: Bring the Importers into Create — no need to download a separate plugin; completely redesigned and integrated; enable in Advanced Settings
* ENHANCEMENT: Major rewrite of the editor to improve performance, usability, and stability
* ENHANCEMENT: Rename top-level admin menu from "Create Cards" to "Create"
* ENHANCEMENT: Add sticky editor toolbar with scroll-based compaction for always-visible save button
* ENHANCEMENT: Add collapsible sections with split-pane layout and auto-collapse on narrow screens
* ENHANCEMENT: Improve drag-and-drop with better drop indicator and arrow button fallback for touch devices
* ENHANCEMENT: Add mobile-responsive layouts for editor toolbar, Products collection, and form sections
* ENHANCEMENT: Revamp card creation flow with smart type detection and allowed type validation
* ENHANCEMENT: Enhance card collection views with advanced filtering options including missing fields filter
* ENHANCEMENT: Improve Recommended Products management with bulk selection, shift+click range select, keyboard shortcuts, and Amazon/Other filtering
* ENHANCEMENT: Redesign Reviews moderation UI with expandable rows, inline editing, advanced filters (rating, content type, sort order), and URL-persisted filter state
* ENHANCEMENT: Revamp In-Editor Post Links for quick navigation from card editor to embedded posts
* ENHANCEMENT: Improve List editor with unified item types, better search, and smoother drag-and-drop
* ENHANCEMENT: Add keyboard shortcuts throughout the app (Shift+? to view all)
* ENHANCEMENT: Optimize JavaScript bundling for faster card and page loading
* ENHANCEMENT: Redesign reader-facing review modal for a smoother experience
* ENHANCEMENT: Robust error reporting system with Create Studio integration
* ENHANCEMENT: Add bulk editing for list items (Premium)
* FIX: Apply Photo Ratio setting to list layouts
* FIX: Resolve WP 6.7 _load_textdomain_just_in_time notice

== Upgrade Notice ==

= 2.5.4 =
This version of Create patches a security related bug. Please update immediately.
