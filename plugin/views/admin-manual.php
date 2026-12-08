<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once TELEMETRY_PLUGIN_DIR . 'views/partials/frame.php';

$sections = [
    'whats-new'   => 'What\'s new',
    'start'       => 'Getting started',
    'videos'      => 'Short videos',
    'how'         => 'How the schedule is built',
    'schedule'    => 'The Schedule screen',
    'library'     => 'Library',
    'grid'        => 'Guide grid',
    'day'         => 'Day editor',
    'preflight'   => 'Pre-flight check',
    // Not "exports": an element with that id becomes window.exports, which makes
    // WordPress's hoverIntent script think it's a CommonJS module and stop working.
    'feeds'       => 'Exports',
    'suggest'     => 'Suggestions',
    'rights'      => 'Rights',
    'campaigns'   => 'Promo campaigns',
    'asrun'       => 'As-run record',
    'mediatailor' => 'AWS MediaTailor',
    'continuous'  => 'Keeping MediaTailor running',
    'trouble'     => 'Troubleshooting',
    'glossary'    => 'Glossary',
];

telemetry_app_open( 'manual', [ 'title' => 'Help' ] );
?>
<div class="tm-help-layout">
    <nav class="tm-toc" aria-label="Contents">
        <h2>Contents</h2>
        <ol>
            <?php foreach ( $sections as $id => $label ) : ?>
                <li><a href="#<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></a></li>
            <?php endforeach; ?>
        </ol>
    </nav>

    <article class="tm-doc">
        <header class="tm-doc-intro">
            <h1>Telemetry user guide</h1>
            <p>Telemetry turns a list of videos into a 24/7 linear channel: a second-accurate schedule, a program guide (XMLTV), and a channel on AWS Elemental MediaTailor that follows that guide. This guide covers version <?php echo esc_html( TELEMETRY_VERSION ); ?>.</p>
        </header>

        <section id="whats-new">
            <h2>What's new</h2>
            <h3>10.9</h3>
            <ul>
                <li><strong>Updates from inside the app.</strong> A few seconds after it opens, Telemetry looks on its GitHub release page for a newer version and tells you if there is one. On an installed Windows copy, <em>Download and install</em> fetches the installer, checks that it is signed by the same publisher as the copy you are running, then closes, updates and reopens. The portable version and the Mac app open the download page instead. <em>Skip this version</em> stops the reminder until the next one.</li>
                <li><em>Help &gt; Check for Updates</em> looks whenever you ask. Untick <em>Check Automatically on Start-up</em> in the same menu if you would rather Telemetry did not contact GitHub by itself.</li>
                <li><strong>Telemetry is now the desktop app only.</strong> The separate WordPress plugin is no longer published with each release.</li>
            </ul>
            <h3>10.8.2</h3>
            <ul>
                <li><strong>A start-up window in the desktop app.</strong> As soon as you open Telemetry, a small window shows the icon and name with a progress bar and percentage, so you can see it is starting. It follows the real steps (starting the built-in server, opening your schedules, loading the screens) and gives way to the main window when everything is ready. The portable version also shows a still picture while it unpacks itself.</li>
            </ul>
            <h3>10.8.1</h3>
            <ul>
                <li><strong>New app icon.</strong> Drawn the same way as the StreamScope icon so the apps look like a family: a rounded square, a play triangle inside a ring, and a row of marks underneath. Telemetry's is orange, its ring is a day dial, and the marks are a lineup. It appears on the desktop app, the installer and in the corner of the side rail.</li>
            </ul>
            <h3>10.8</h3>
            <ul>
                <li><strong>The Streaming Idiot look.</strong> Telemetry now wears the Streaming Idiot style guide by default: a dark navy stage, orange for actions, Syne headlines with Inter for everything else, pill buttons, and the orange-pink-purple gradient along the top of each screen. It follows the Light, Dark or System switch: dark is the navy stage, light keeps the navy frame around white reading areas.</li>
                <li>The earlier look is still there as <em>Standard</em>, with the other themes, in the theme menu and in Settings. If you had already picked a theme, it stays as you chose.</li>
                <li>The fonts ship with Telemetry, so nothing is loaded from outside.</li>
            </ul>
            <h3>10.7.1</h3>
            <ul>
                <li>The preview player's clock no longer changes width as it counts, which made the text under the player grow and shrink and the page scrollbar appear and disappear. Its digits are now equal width, each status line stays on one line, and the page always keeps room for its scrollbar.</li>
            </ul>
            <h3>10.7</h3>
            <ul>
                <li><strong>Setup wizard.</strong> The first screen asks four questions (name, your video links, how often the lineup repeats, what plays in gaps) and builds a working channel, with the first block filled in.</li>
                <li><strong>Paste video links.</strong> In the Library, paste one link per line and Telemetry names each video and measures its length. Put <em>Title |</em> before a link to name it yourself.</li>
                <li><strong>Fill it for me.</strong> A button in the Suggestions block fills the rest of the block from the Library: series in order, nothing repeated until it has to be.</li>
                <li><strong>Undo and redo.</strong> Ctrl+Z and Ctrl+Y (or the arrows in the top bar) on the Schedule screen, and in the Day editor. Removing a row no longer asks first; the message that follows has an Undo button.</li>
                <li><strong>Everyday words.</strong> A setting that says "filler" for B-roll, "lineup" for sequence, "cycle" for block, "safety check" for pre-flight and "aired log" for as-run.</li>
                <li><strong>Home.</strong> A new first screen: what is on air on each channel, what needs attention, the next step and recent activity.</li>
                <li><strong>Sample channel.</strong> Try Telemetry with ready-made sample videos, from the first screen or Settings, and remove them with one click.</li>
                <li><strong>Search.</strong> The magnifier in the top bar, or Ctrl+K, finds screens, settings, help topics, channels, videos and campaigns.</li>
                <li><strong>Short videos</strong> in Help: see <a href="#videos">Short videos</a>.</li>
                <li><strong>Publish.</strong> One button on the Schedule screen saves, checks the schedule and shows the links to share, each with a Copy button.</li>
            </ul>
            <h3>10.6</h3>
            <ul>
                <li><strong>Settings screen.</strong> One place for the main settings: theme and light or dark, the next-step tips and suggestions, the rights warning, how long the as-run record is kept, and every channel-level setting (name, guide ID, playback URL, schedule start and block length, gaps and breaks, AWS MediaTailor). Saving channel settings there leaves the sequence and lists untouched and can be undone from History on the Schedule screen. The same settings still work where they always were.</li>
<?php if ( defined( 'TELEMETRY_DESKTOP' ) ) : ?>
                <li><strong>Time zone.</strong> The desktop app can now run its schedules in a time zone other than this computer's: Settings &gt; General.</li>
<?php endif; ?>
            </ul>
            <h3>10.5</h3>
            <ul>
                <li><strong>Themes.</strong> The theme menu in the top bar (the brush button) now offers 19 themes carried over from the StreamScope project, from the two high-visibility <em>Clear</em> themes to <em>Glass</em>, <em>Broadcast rack</em>, <em>Crimson houndstooth</em>, <em>Cartoon</em> and <em>Christmas</em>. Pick one and it applies at once and is remembered for you on every Telemetry screen. <em>Standard</em> is the original look and still follows the Light, Dark or System switch.</li>
                <li>Each theme brings its colors, font, corner shape and page background. Text colors are adjusted where needed so everything stays readable.</li>
                <li>Status badges on the As-run and Promos screens now use tinted backgrounds, which read better in every theme.</li>
            </ul>
            <h3>10.4</h3>
            <ul>
                <li><strong>Next-step tips.</strong> A card in the bottom-right corner of every screen says what to do next and takes you there: add videos, build the sequence, fill the gaps, check the links, publish. It works from your real data, reminds you to save while you have unsaved changes, and can be shrunk, skipped or turned off. See <a href="#start">Getting started</a>.</li>
                <li>The block status in the top bar now reads "left to fill" or "over the block", with a fuller explanation on hover.</li>
                <li>Easier to hit text buttons (Skip, Delete, Clear), and the red On air and Now badges are darker so their text is easier to read.</li>
            </ul>
            <h3>10.3</h3>
            <ul>
                <li><strong>Suggestions.</strong> The Schedule screen and the Day editor now suggest what to add next, from the last item's series, title and metadata and from the time left to fill. See <a href="#suggest">Suggestions</a>.</li>
            </ul>
            <h3>10.2</h3>
            <ul>
                <li><strong>Rights.</strong> Give a library asset a licence window and a number of runs allowed. The Library, the save notice and Health warn when it is scheduled outside them. See <a href="#rights">Rights</a>.</li>
                <li><strong>Promo campaigns.</strong> A new <em>Promos</em> screen: run chosen promos in the automatic promo breaks between two dates, on chosen channels, at a chosen share and time of day. See <a href="#campaigns">Promo campaigns</a>.</li>
                <li><strong>As-run record.</strong> A new <em>As-run</em> screen keeps what aired each day, can be checked against a log from your playout system, and downloads as a CSV. See <a href="#asrun">As-run record</a>.</li>
                <li>Library CSV: three new columns for rights.</li>
            </ul>
            <h3>10.1.2</h3>
            <ul>
                <li><strong>MediaTailor: <code>--public</code>.</strong> The setup script can now set the channel's access policy, so the playback URL works without a trip to the AWS console. Every run also tells you when a channel still has no policy. The <a href="#mediatailor">AWS MediaTailor</a> help is now a full guide: AWS setup, the permissions to grant, publishing, reading back, and a problem table.</li>
            </ul>
            <h3>10.1.1</h3>
            <ul>
                <li><strong>CSV import follows your column headings.</strong> Columns can be in any order, and you can leave out the ones you don't use. A file with no heading row is read in the export's order. The result message now says how many rows were skipped, given a default 30-minute duration, or had an unusable stream URL.</li>
                <li><strong>Library search</strong> finds accented and non-English letters whatever their case, and also looks in the series and episode names.</li>
                <li>Saving a preset under a name that already exists updates that preset instead of adding a second one with the same name.</li>
                <li>The Delete channel prompt names the channel and is styled as a destructive action.</li>
            </ul>
            <h3>10.1</h3>
            <ul>
                <li><strong>Easier to read.</strong> Darker small text, nothing smaller than 11px, and lighter off-air hatching.</li>
                <li><strong>Questions appear in the page</strong> instead of in browser pop-ups.</li>
                <li><strong>Schedule screen.</strong> Each settings box shows a summary in its header; rows have Move up and Move down buttons; start times show seconds only when needed; automatic breaks are quieter; the color theme is in a menu.</li>
                <li><strong>Guide grid.</strong> Jump to Now, Morning, Afternoon or Evening; click any block to open that channel's Day editor at that time.</li>
                <li><strong>Library.</strong> Sort by any column, show 15, 50 or 100 per page, a Series column, and the bulk-edit bar appears above the list when assets are ticked.</li>
                <li><strong>Health.</strong> Tick <em>This channel doesn't use MediaTailor</em> in a channel's AWS MediaTailor box to hide those rows.</li>
            </ul>
            <h3>10.0</h3>
            <ul>
                <li><strong>Series.</strong> Give library assets the same <em>Series</em> name and they become its episodes. A sequence row with that name in <em>Series slot</em> plays the next episode each time the sequence reaches it, in season/episode order, then starts again.</li>
                <li><strong>Weekly layouts and day templates.</strong> In the Day editor's More menu: <em>Save for every (weekday)</em> airs a layout on that weekday from then on, except on dates with a layout of their own; <em>Save as a template</em> keeps a named layout you can load on any date.</li>
                <li><strong>Health.</strong> A new screen: what's on air, off-air time in the next 48 hours, the nightly check of every upcoming video link, when the MediaTailor job last fetched its script, an activity log, and a backup download and restore for each channel.</li>
                <li><strong>History.</strong> Each save keeps the channel as it was before (the last 10), in the Schedule screen's History box, with a Restore button.</li>
                <li><strong>Unsaved changes.</strong> The button beside <em>Save changes</em> lists what a save will add, remove and change, and the page asks before you leave with changes unsaved.</li>
                <li><strong>More pre-flight checks.</strong> Programs that repeat within a set number of hours (Gaps and breaks), and videos whose renditions differ from the rest of the channel, which MediaTailor needs to match.</li>
                <li><strong>Library.</strong> Edit an asset, change many at once (category, rating, series, find-and-replace in addresses, delete), and a CSV with every field.</li>
                <li><strong>Import a day from a spreadsheet.</strong> Day editor, More menu: paste rows of start time, length and title.</li>
                <li><strong>On your website.</strong> <code>[telemetry_guide channel="key"]</code> shows what's on now and the day's programs; <code>[telemetry_player channel="key"]</code> plays the channel's Playback URL. Both need <em>Show this channel on the public site</em> turned on in the channel's Channel box. Export also has a calendar (ICS) feed.</li>
            </ul>
            <h3>9.10.0</h3>
            <ul>
                <li><strong>Pre-flight and Export in the Day editor.</strong> Pre-flight checks the day you're editing: off-air time, items that get cut or never air, missing breaks, and every video's real length, with <em>Use video length</em>, <em>Autofill gaps</em> and <em>Save day</em> right in the results. The Export menu has the channel's feeds and MediaTailor files, plus a rundown, a printable page and an XMLTV guide for just that date.</li>
                <li>The Day editor's item panel has a <em>Stream URL</em> field, so you can fix a missing or wrong link without leaving the day.</li>
            </ul>
            <h3>9.9.0</h3>
            <ul>
                <li><strong>Dark mode.</strong> Choose <em>Light</em>, <em>Dark</em> or <em>System</em> in the top bar of any Telemetry screen. <em>System</em> (the default) follows your computer's light or dark setting; the small sun or moon on its icon shows which one is on. Dark mode uses deep blue-grey surfaces and off-white text rather than pure black and white, which is easier on the eyes in long sessions or a dim room. Your choice is saved to your WordPress account, so it follows you to other computers, and other admins keep their own.</li>
            </ul>
            <h3>9.8.0</h3>
            <ul>
                <li><strong>Day editor.</strong> Lay out a single date by hand: the whole day on a timeline, your content on the right. Drag items to the time they should air, then <em>Autofill gaps</em> adds breaks and B-roll by the channel's own settings. That date then airs your layout in every feed, the guide grid and MediaTailor; every other day keeps the regular schedule. See <a href="#day">Day editor</a>.</li>
                <li>The guide grid links each channel to its day in the Day editor and marks days that have their own layout.</li>
                <li>The Help page no longer breaks the WordPress admin bar menus.</li>
            </ul>
            <h3>9.7.0</h3>
            <ul>
                <li><strong>A refreshed look.</strong> New colors, bundled IBM Plex fonts and a color-bar strip across the top bar. Each category keeps one color everywhere: cyan for features, magenta for promos, yellow for ads, periwinkle for B-roll and red for live. Ad, promo and B-roll rows in the sequence are lightly tinted, so each hour reads program, ads, then B-roll at a glance.</li>
                <li><strong>No outside requests.</strong> The fonts ship with the plugin, so the admin screens don't load anything from Google or other sites.</li>
            </ul>
            <h3>9.6.0</h3>
            <ul>
                <li><strong>Feed links that keep working.</strong> Every link in the Export menu now carries the channel's secret, the same one the MediaTailor link already used. EPG apps, IPTV players and scheduled jobs can read the feeds without logging in, and the links don't expire. <em>Create new links</em> replaces all of them at once. Links copied from 9.5.1 or earlier stop working; copy them again from the Export menu.</li>
                <li><strong>The guide rolls forward.</strong> The XMLTV, M3U8, CSV and printable feeds now cover today and the following days (<em>Days in guide</em>), however long ago the channel started. Before, they stopped at the start date plus <em>Days to generate</em>, so the guide went stale.</li>
                <li><strong>Long-running channels.</strong> MediaTailor exports for channels that started long ago no longer slow down or come back empty.</li>
                <li>The compiled playlist file in <code>wp-content/uploads/telemetry/</code> is gone: it was readable by anyone who guessed its address. The preview player plays the M3U8 feed instead. The old files are deleted on update.</li>
                <li>Saving a channel is all-or-nothing: if the database reports an error, nothing changes.</li>
                <li>A fresh install shows a <em>Create your first channel</em> screen.</li>
                <li>Deleting a channel also retires its feed links, so a new channel with the same name gets new ones.</li>
                <li>The MediaTailor script skips a run if the previous one is still going. The program limit is now at most 2000 per run.</li>
                <li>select2 and hls.js ship with the plugin instead of loading from a CDN, and Google Fonts are no longer loaded.</li>
                <li>The library search in the workspace loads results from the server, so large libraries no longer slow the page down.</li>
                <li><strong>Breaks play straight after a program</strong> (a due ad, then a due promo), and B-roll in the sequence never triggers or counts toward a break. Each slot runs program, ads, then B-roll. This moves breaks that used to come just before the next item, so if you use MediaTailor, run the script once with <code>--prune</code> after updating.</li>
                <li><strong>Verify all durations</strong> on the Library page measures every asset's real length from its link, updates the ones that differ, and reports the results in the right-hand column.</li>
                <li><strong>Fill to the hour</strong> (was <em>Fill to block end</em>) inserts B-roll so programs start at the top of the hour, then fills the block.</li>
                <li><strong>Pre-flight measures MP4 and MOV files</strong> as well as HLS playlists, by reading the length from the file's header. A new <em>Use all video lengths</em> button corrects every flagged row at once, Fixed-event templates included.</li>
            </ul>
            <h3>9.5.1</h3>
            <ul>
                <li><strong>Daylight saving time.</strong> Locked items and block edges now keep their clock time when the clocks change. Before, an item locked to 18:00 aired at 17:00 after clocks went back, in the guide, the Guide grid and MediaTailor alike. On a changeover day the block is simply 23 or 25 hours long. A time that doesn't exist that day (02:30 when clocks go forward) airs an hour later.</li>
                <li>The Guide grid shows all 25 hours on the day clocks go back (it used to stop an hour early).</li>
                <li>The compiled playlist is now saved in <code>wp-content/uploads/telemetry/</code>, so plugin updates no longer delete it. It's rebuilt there automatically the first time you open each channel.</li>
                <li>Removed old copies and unused files from the plugin folder.</li>
            </ul>
            <div class="tm-note is-warn">If you run the MediaTailor script from cron, it picks up the corrected times on its next run. Run it once with <code>--prune</code> to replace upcoming programs that were already sent with the old times.</div>
            <h3>9.5</h3>
            <ul>
                <li>A new application layout: screens in the left rail, the channel switcher and an <strong>On air / Next</strong> readout in the top bar, and the four lists on tabs.</li>
                <li>The Library has a searchable table, an Add asset panel and CSV import side by side. Saving an asset no longer adds backslashes, and large CSV imports no longer overwrite each other.</li>
                <li>This guide was rewritten for everything below.</li>
            </ul>
            <h3>9.2 – 9.4</h3>
            <ul>
                <li><strong>One schedule engine.</strong> The workspace, Guide grid, pre-flight and every export now calculate the schedule the same way, so they always agree.</li>
                <li><strong>Locked start times</strong> are honored in the exports, with gaps filled and overruns cut.</li>
                <li><strong>Pre-flight</strong> measures each video's real length (HLS playlists and MP4 / MOV files) and compares it with the schedule.</li>
                <li><strong>AWS MediaTailor export</strong>, including a rolling channel that keeps the same playback URL.</li>
            </ul>
        </section>

        <section id="start">
            <h2>Getting started</h2>
            <p><strong>Next-step tips.</strong> A small card in the bottom-right corner of every screen says what to do next (add videos, build the sequence, fill the gaps, check the links, publish) and takes you there. It works from your real data, so steps tick themselves off. While you have unsaved changes it reminds you to save. Use the dash to shrink it to a button, <em>Skip this step</em> to move on, or the buttons here to switch it off or start over.</p>
            <?php echo Telemetry_Coach::help_controls(); // escaped inside ?>
            <ol>
                <li><strong>Add videos to the Library.</strong> Open <em>Library</em> in the left rail and add each video with its duration and stream URL, or import a CSV.</li>
                <li><strong>Create a channel.</strong> Open the channel switcher in the top bar and enter a name under <em>New channel</em>.</li>
                <li><strong>Set the schedule.</strong> In the <em>Schedule</em> settings on the right, choose the start date and time, the block length and how many days the guide should cover.</li>
                <li><strong>Build the sequence.</strong> On the <em>Sequence</em> tab, find videos in the search box under the list and click <em>Add to sequence</em>. Drag rows to reorder them.</li>
                <li><strong>Add fill and breaks</strong> on the <em>B-roll</em> and <em>Breaks</em> tabs, and turn them on under <em>Gaps and breaks</em>.</li>
                <li><strong>Check it.</strong> Click <em>Pre-flight</em> in the top bar and fix anything it flags.</li>
                <li><strong>Save changes.</strong> The schedule, guide and playlist update immediately.</li>
            </ol>
        </section>

        <section id="videos">
            <h2>Short videos</h2>
            <p>Six silent clips of about half a minute each, with captions, recorded in Telemetry itself. They show the screens as they are in this version.</p>
            <?php
            $tm_clips = [
                'start'    => [ 'Getting started', 'The four-question setup builds your first channel.' ],
                'library'  => [ 'Library', 'Paste links to add videos, then add series and rights.' ],
                'schedule' => [ 'Schedule', 'Suggestions, Fill it for me, Undo and Publish.' ],
                'day'      => [ 'Day editor', 'Give one date its own lineup.' ],
                'home'     => [ 'Home', 'What is on air and what needs attention.' ],
                'look'     => [ 'Search, Settings and themes', 'Find anything with Ctrl+K, pick a theme, switch to everyday words.' ],
            ];
            foreach ( $tm_clips as $tm_clip => $tm_c ) :
                if ( ! file_exists( TELEMETRY_PLUGIN_DIR . 'assets/video/' . $tm_clip . '.webm' ) ) continue; ?>
                <figure class="tm-help-video">
                    <video controls preload="none" playsinline poster="<?php echo esc_url( TELEMETRY_PLUGIN_URL . 'assets/video/' . $tm_clip . '.jpg' ); ?>" src="<?php echo esc_url( TELEMETRY_PLUGIN_URL . 'assets/video/' . $tm_clip . '.webm' ); ?>" aria-label="<?php echo esc_attr( $tm_c[0] . ' video' ); ?>"></video>
                    <figcaption><strong><?php echo esc_html( $tm_c[0] ); ?>.</strong> <?php echo esc_html( $tm_c[1] ); ?></figcaption>
                </figure>
            <?php endforeach; ?>
        </section>

        <section id="how">
            <h2>How the schedule is built</h2>
            <p>Everything in Telemetry (the workspace preview, the Guide grid, pre-flight and every export) comes from one schedule engine. It works through time in <strong>blocks</strong>:</p>
            <div class="tm-flow">
                <div><strong>1. Start a block</strong>at the start time, then every block length after that</div>
                <div><strong>2. Play the sequence</strong>top to bottom, with breaks inserted when they're due</div>
                <div><strong>3. Honor locks</strong>locked items start on time; content is filled before them or cut</div>
                <div><strong>4. Finish the block</strong>fill what's left with B-roll, or leave it off air</div>
            </div>
            <h3>Blocks</h3>
            <p>The day is cut into blocks of the length you choose (for example 4 hours). Each block plays the whole sequence from the top. If the sequence is shorter than the block, the rest is filled with B-roll, or left off air if gap filling is off. If it's longer, the block runs over and the next block starts late; the status in the top bar shows how much.</p>
            <h3>Breaks</h3>
            <p>When breaks are on, Telemetry counts sequence content as it plays. Once <em>Ad every</em> minutes have passed it inserts the next ad from the Breaks list before the next item, and once <em>Promo every</em> minutes have passed it inserts the next promo. Ads and promos rotate in list order.</p>
            <h3>Locked start times</h3>
            <p>Click the lock on a sequence row to pin it to a time. The time is measured from the start of its block, so with a 24-hour block a locked item airs at the same clock time every day.</p>
            <ul>
                <li>If the items before it end early, the gap is filled with B-roll (or left off air), shown as a striped band in the list.</li>
                <li>If they run long, they're cut at the locked time and the row turns red. This is also how MediaTailor handles fixed start times.</li>
            </ul>
            <p>Unlocked rows show their calculated start time in grey and update as you edit.</p>
            <h3>Off air</h3>
            <p>Any time not covered by the sequence, breaks or B-roll is off air. It's left out of the XMLTV guide and the playlist, appears as hatched space in the Guide grid, and is filled by the filler slate on MediaTailor.</p>
        </section>

        <section id="schedule">
            <h2>The Schedule screen</h2>
            <h3>Top bar</h3>
            <table>
                <tr><th style="width:160px">Item</th><th>What it does</th></tr>
                <tr><td>Channel</td><td>Switch channels, or create a new one.</td></tr>
                <tr><td>On air / Next</td><td>What the saved schedule is playing right now and what's next. Shows <em>Standby</em> before the start date and <em>Ended</em> after the last generated day.</td></tr>
                <tr><td>Block status</td><td>Green when the first block is exactly full, amber when it's short, red when it runs over. Updates as you edit, before you save.</td></tr>
                <tr><td>Pre-flight</td><td>Checks the schedule and every video. See <a href="#preflight">Pre-flight check</a>.</td></tr>
                <tr><td>Export</td><td>Guide, rundown, playlist and MediaTailor downloads. See <a href="#feeds">Exports</a>.</td></tr>
                <tr><td>Save changes</td><td>Saves the channel. Feeds and MediaTailor use the saved version straight away.</td></tr>
            </table>
            <h3>Lists</h3>
            <table>
                <tr><th style="width:160px">Tab</th><th>Purpose</th></tr>
                <tr><td>Sequence</td><td>The programs, played top to bottom in every block.</td></tr>
                <tr><td>Breaks</td><td>Promos and ads that play straight after a program when breaks are on: a due ad, then a due promo. <em>Ad every</em> and <em>Promo every</em> count minutes of programs since the last one. B-roll in the sequence (category <em>B-roll</em>) never triggers or counts toward a break, so each slot runs program, ads, then B-roll. Set an item's category to <em>Ad</em> or <em>Promo</em>.</td></tr>
                <tr><td>B-roll</td><td>Filler for gaps and block ends, rotated in order.</td></tr>
                <tr><td>Fixed events</td><td>Templates for items that air at a set time. They don't air on their own; <em>Add to sequence</em> places a locked copy in the sequence.</td></tr>
            </table>
            <h3>Rows</h3>
            <ul>
                <li>Edit the title and duration directly in the row. Durations are <kbd>HH:MM:SS</kbd>; a bare number is read as seconds.</li>
                <li>The colored stripe shows the category. The dot shows the last pre-flight result: green plays, amber has a warning, red has a problem.</li>
                <li>The pencil opens the details: description, stream URL with a <em>Check</em> button, VOD source, episode name, season and episode, rating, year, thumbnail and the New and Live flags used in the guide.</li>
                <li>Drag the handle on the left to reorder.</li>
            </ul>
            <h3>Filling gaps</h3>
            <p><em>Fill to the hour</em> adds B-roll so programs start at the top of the hour. Before any program that would start partway through an hour and run past the next hour mark, it inserts enough B-roll to move that program to the top of the hour. Then it fills the rest of the block. When breaks are on, it first adds the due ads and promos to the sequence as rows straight after each program, so every slot reads program, ads, then B-roll, and the times you see are the times that air. Until you click it, breaks the schedule adds on its own show as yellow <em>Automatic break</em> lines between items. Locked items, programs that already start on the hour and programs that end by the next hour mark are left where they are. A program longer than an hour still starts on the hour, then runs across the hours it needs. The block lines up with clock hours when its start time is on the hour. A gap before a locked item has its own <em>Fill with B-roll</em> button.</p>
            <h3>Settings</h3>
            <table>
                <tr><th style="width:160px">Setting</th><th>Effect</th></tr>
                <tr><td>Start date and time</td><td>When the first block starts, <?php echo defined( 'TELEMETRY_DESKTOP' ) ? 'in the time zone chosen in Settings' : 'in this site&#8217;s time zone (Settings &gt; General in WordPress)'; ?>.</td></tr>
                <tr><td>Block length</td><td>How long each block is before the sequence starts again.</td></tr>
                <tr><td>Days in guide</td><td>How many days the guide, rundown and playlist cover, starting today and rolling forward each day (1 to 366). MediaTailor isn't limited by this; see <a href="#continuous">Keeping MediaTailor running</a>.</td></tr>
                <tr><td>When there's a gap</td><td>Fill with B-roll, or leave off air.</td></tr>
                <tr><td>Breaks, Promo every, Ad every</td><td>Turn breaks on and set how often they play.</td></tr>
                <tr><td>Channel name and ID</td><td>The name shown in the guide, and the channel ID used in the XMLTV feed.</td></tr>
                <tr><td>Presets</td><td>Save the current sequence by name and load it later, replacing the sequence.</td></tr>
                <tr><td>Preview player</td><td>Plays the saved schedule (the M3U8 feed) item by item and highlights the row that's playing.</td></tr>
            </table>
        </section>

        <section id="library">
            <h2>Library</h2>
            <p>The library holds every video you can schedule. Anything added here can be found from the search box under each list on the Schedule screen.</p>
            <ul>
                <li><strong>Add asset</strong> needs a title and a duration in seconds. Add an HLS stream URL (<code>.m3u8</code>) if the video will go to MediaTailor.</li>
                <li><strong>Import from CSV</strong> expects the columns <code>Title, Duration (seconds), Category, URL, Description</code>, with a header row. Categories are <code>feature</code>, <code>promo</code>, <code>commercial</code>, <code>broll</code> and <code>live</code>.</li>
                <li><strong>Export CSV</strong> in the top bar downloads the library in the same format.</li>
                <li>Deleting an asset, or emptying the library, doesn't change channels: items already in a list keep their own copy.</li>
            </ul>
                    <h3>Verify durations</h3>
            <p><em>Verify all durations</em>, at the top of the right-hand column, checks every asset's link and measures the real video length, the same way pre-flight does: HLS playlists and MP4 / MOV files. It then updates every duration that differs and shows a report: how many videos were verified, how many were updated, how many were already correct, and which ones couldn't be measured or reached, and why. Assets that share a link are checked once. The report stays until the next run. Channels that already use an asset keep their own copy of its duration; run pre-flight on the channel and use <em>Use all video lengths</em> to update them.</p>
</section>

        <section id="grid">
            <h2>Guide grid</h2>
            <p>The Guide grid shows every channel for one day on a real time axis, so each program's width matches its length. Use the arrows or the date box to change day, and the time windows to zoom into four hours.</p>
            <ul>
                <li>B-roll clips that run back to back are drawn as one <em>B-roll fill</em> block; hover it to see the clips.</li>
                <li>Hatched blocks are off air. Programs cut short by a locked item are marked <em>cut</em>.</li>
                <li>The red line marks the current time.</li>
                <li>Click a channel's name to open it on the Schedule screen, or <em>Customize this day</em> to open that date in the Day editor. Days with their own layout are marked <em>Custom day</em>.</li>
            </ul>
        </section>

        <section id="day">
            <h2>Day editor</h2>
            <p>The Day editor gives one date its own layout, for a holiday, a live event or a special. Open it from the <em>Day editor</em> rail item, <em>Customize a day</em> on the Schedule screen, or a channel's link in the Guide grid. Use the arrows or the date box to pick the day.</p>
            <h3>Building a day</h3>
            <ul>
                <li><strong>The timeline</strong> shows the whole day, midnight to midnight, with time running down. The narrow <em>Regular schedule</em> lane shows what would air without a custom layout; you can drag items from it too.</li>
                <li><strong>Add content</strong> on the right finds items in the Library or in this channel's Sequence, Breaks, B-roll and Fixed events. Drag one onto the day: it starts where you drop it. Drops snap to the grid you choose (5 minutes by default) and to the end of the item before, so back-to-back is easy.</li>
                <li><strong>Without dragging:</strong> click empty time (or type a time in <em>Add at</em>) to set where <strong>+</strong> puts things. Each add moves that point to the end of the new item, so you can build a run by clicking <strong>+</strong> repeatedly. A fixed event's <strong>+</strong> places it at its own time.</li>
                <li><strong>Changing items:</strong> drag an item to move it, or select it and use the panel on the right to set its exact start, length, title or category. With an item selected, the arrow keys move it by the snap step (Shift moves 10 seconds) and Delete removes it.</li>
                <li><strong>Start from regular schedule</strong> copies what the regular schedule airs that day, so you can change a few things instead of starting empty.</li>
            </ul>
            <h3>Autofill gaps</h3>
            <p>Autofill uses the channel's <em>Gaps and breaks</em> settings, the same rules as the regular schedule:</p>
            <ol>
                <li><strong>Breaks:</strong> straight after each program, a due ad and then a due promo. A break goes in only if it fits before the next item, because nothing you placed is moved. Programs placed back to back get no break between them; leave a little room if you want one.</li>
                <li><strong>B-roll:</strong> every empty stretch is filled with the B-roll list in rotation, with the last clip cut to fit.</li>
            </ol>
            <p>Autofill marks what it adds. Running it again replaces its own items, and anything you drop on top of them replaces them. Moving or editing an autofill item makes it yours, so Autofill leaves it alone. <em>Remove autofill</em> in the <strong>&hellip;</strong> menu takes them all out.</p>
            <h3>What airs</h3>
            <ul>
                <li>Items play at the times you set. If an item runs into the next one, it's cut there; the timeline marks it with a red dashed edge and a note.</li>
                <li>Empty time is off air (MediaTailor plays the filler slate). The summary above the timeline shows how much is left.</li>
                <li><strong>Midnight at the start:</strong> a program or break still playing from the day before finishes, unless you pin something before it ends. B-roll or off-air time stops at midnight.</li>
                <li><strong>Midnight at the end:</strong> the last item can run past midnight. The regular schedule then picks up at its next program boundary rather than joining a program part-way; the time until then is B-roll (or off air if gap filling is off). The timeline shows where it resumes.</li>
                <li><strong>Save day</strong> stores the layout. The guide feeds and the Guide grid use it straight away, and MediaTailor picks it up on its next run. <em>Use regular schedule</em> deletes the layout and puts the regular schedule back.</li>
                <li>A custom day doesn't change the regular schedule: the day after it carries on exactly as before.</li>
            </ul>
            <h3>Pre-flight and Export</h3>
            <ul>
                <li><strong>Pre-flight</strong> in the top bar checks this day as it is on screen, saved or not. Under <em>Schedule</em> it lists off-air time, items cut short or hidden by the next one, items before the channel starts, a day with no ads or promos while breaks are on, and unsaved changes, with buttons to <em>Autofill gaps</em>, <em>Save day</em> or <em>Show</em> the spot. Under <em>Media</em> it checks each video once, however often it airs, and compares its real length with the day's. <em>Use video length</em> updates every use of that video: an item set to play in full plays the new length; one set shorter than the video stays as it is. <em>Edit</em> selects the item so you can fix its stream URL in the panel.</li>
                <li>On a day that still follows the regular schedule, pre-flight lists that day's videos for information; change their lengths with pre-flight on the Schedule screen.</li>
                <li><strong>Export</strong> has three exports for just this date (a CSV rundown, a printable page and an XMLTV guide, from midnight to midnight), then the channel's own feeds and MediaTailor files, the same as on the Schedule screen. Exports use the saved layout; the menu says so when you have unsaved changes. If this date is beyond <em>Days in guide</em>, the channel feeds don't include it, and the menu says that too.</li>
            </ul>
            <div class="tm-note">A day can hold up to 2,000 items. Short B-roll clips use them up fastest, so longer filler clips are better for long stretches.</div>
        </section>

        <section id="preflight">
            <h2>Pre-flight check</h2>
            <p>Run pre-flight before saving changes you plan to put on air. It checks the schedule and every stream URL, and lists problems first.</p>
            <table>
                <tr><th style="width:200px">Check</th><th>What it means</th></tr>
                <tr><td>Block full, short or over</td><td>Short blocks are fine when B-roll fills the rest; otherwise that time is off air.</td></tr>
                <tr><td>Empty lists</td><td>Breaks or B-roll turned on with nothing in the list.</td></tr>
                <tr><td>Missing stream URL</td><td>The item is left out of the playlist, so playout runs ahead of the guide.</td></tr>
                <tr><td>Plays, length matches</td><td>The playlist loads, and its real length is within 2 seconds of the scheduled duration.</td></tr>
                <tr><td>Length mismatch</td><td>The real video is longer or shorter than scheduled. Use <em>Use video length</em> to correct the row, or <em>Use all video lengths</em> to correct every flagged row at once. Then save.</td></tr>
                <tr><td>Not an HLS playlist</td><td>The address returns something else, often an error page.</td></tr>
                <tr><td>Live stream</td><td>The playlist has no end, so its length can't be checked.</td></tr>
                <tr><td>HTTP errors</td><td>The server refused the request or the file doesn't exist.</td></tr>
            </table>
            <p>Click any item in the results to jump to its row with the URL field ready to edit. For a playlist with several quality levels, pre-flight measures every one and uses the shortest, which is the length MediaTailor plays; the result says when they differ.</p>
            <p>For MP4 and MOV files, pre-flight reads the length from the file's header with a few small requests; it never downloads the video. It can't measure WebM or other formats, streaming (fragmented) MP4s, or an MP4 whose header comes after the video on a server that doesn't allow partial downloads. Those rows say why. Converting the file with "fast start" (for example <code>ffmpeg -i in.mp4 -c copy -movflags +faststart out.mp4</code>) puts the header first.</p>
        </section>

        <section id="feeds">
            <h2>Exports</h2>
            <table>
                <tr><th style="width:180px">Export</th><th>Use</th></tr>
                <tr><td>XMLTV guide</td><td>The program guide feed for EPG apps and set-top boxes. Each program carries its episode name, description, year, category, length, thumbnail, season/episode, rating and New flag where you've filled them in. Off-air time is left out.</td></tr>
                <tr><td>CSV rundown</td><td>Every item with its start time (UTC, then the site's time zone in the last four columns), duration, category and type, including off-air rows.</td></tr>
                <tr><td>M3U8 playlist</td><td>A list of the scheduled videos, used by the preview player. It isn't a standard HLS stream; use the MediaTailor export to broadcast.</td></tr>
                <tr><td>Printable schedule</td><td>A readable page of the full schedule.</td></tr>
                <tr><td>This day (Day editor)</td><td>A CSV rundown, printable page or XMLTV guide covering one date, midnight to midnight. The links are the channel's feed links with <code>&amp;date=YYYY-MM-DD</code> added.</td></tr>
                <tr><td>MediaTailor setup script / plan</td><td>See <a href="#mediatailor">AWS MediaTailor</a>.</td></tr>
            </table>
            <div class="tm-note is-warn">The links in the Export menu contain the channel's secret, so EPG apps and scheduled jobs can read them without logging in. Anyone with a link can read that feed, so share them only with the apps that need them. <em>Create new links</em> (under <em>Keep MediaTailor up to date</em>) replaces every link for the channel.</div>
        </section>

        <section id="suggest">
            <h2>Suggestions</h2>
            <p>As you build a schedule, Telemetry suggests what to add next from the library. Each suggestion says why it is there, and <strong>Add</strong> places it.</p>
            <ul>
                <li><strong>Schedule screen</strong>: a <em>Suggestions</em> block sits under the sequence. It follows the last program in the sequence and the time left in the block, and updates each time you add, remove or change a row. Click its heading to fold it away.</li>
                <li><strong>Day editor</strong>: the <em>Suggested</em> tab in <em>Add content</em>. It follows the item before the <em>Add at</em> time and the free time after it, up to the next item you placed.</li>
            </ul>
            <table>
                <tr><th style="width:200px">What it looks at</th><th>How it counts</th></tr>
                <tr><td>Series</td><td>The next episode after the last item comes first; other episodes of that series follow. Episodes are ordered by their season/episode field.</td></tr>
                <tr><td>Title</td><td>Assets whose titles share a meaningful word with the last item. In the Day editor, what you type in the search box counts too.</td></tr>
                <tr><td>Metadata</td><td>The same rating, year or (other than Feature) category as the last item.</td></tr>
                <tr><td>Time left</td><td>An asset that fills the remaining time ranks highest, then ones that fit, longest first. Anything that would run over is listed last and marked. With more than two hours free, fitting alone isn't a reason to suggest something.</td></tr>
                <tr><td>Rights</td><td>Assets whose rights have ended or not started are never suggested; ones ending soon say so.</td></tr>
                <tr><td>Already scheduled</td><td>Marked, and ranked lower.</td></tr>
            </table>
            <p>Nothing is suggested when the library has nothing related and there is plenty of room: the block stays hidden rather than guessing. Suggestions for the sequence are programs only; promos, ads and B-roll are left to their own lists.</p>
        </section>

        <section id="rights">
            <h2>Rights</h2>
            <p>Each library asset can carry the terms it was licensed on. Open an asset in the <strong>Library</strong> and fill in the <em>Rights</em> box:</p>
            <table>
                <tr><th style="width:180px">Field</th><th>Meaning</th></tr>
                <tr><td>May air from / Through</td><td>The licence window. Both dates are included. Leave one empty for "no limit on that side".</td></tr>
                <tr><td>Runs allowed</td><td>The most times the asset may air. Empty means no limit.</td></tr>
            </table>
            <p>Telemetry then warns you, and never blocks you:</p>
            <ul>
                <li><strong>Library</strong>: a line under each title shows where it stands: rights ending within 14 days, ended, not started yet, and runs used out of runs allowed.</li>
                <li><strong>Saving a schedule</strong>: a <em>Rights</em> notice lists assets scheduled outside their window, or more often than allowed, from today through the channel's guide days.</li>
                <li><strong>Health</strong>: each channel gets a <em>Rights</em> line when something is wrong.</li>
            </ul>
            <p><strong>How runs are counted.</strong> Runs that aired before today come from the <a href="#asrun">as-run record</a> (items marked missed don't count); runs from today on are counted from the schedule. Counts cover every channel.</p>
            <p><strong>How an airing is matched to its asset.</strong> Schedule rows are copies of library assets, so an airing is matched by its stream URL, or by its title if the URL differs. Renaming a row in the schedule doesn't lose its rights; giving it a different URL <em>and</em> a different title does.</p>
            <p>The library CSV has three more columns, <em>Rights start</em>, <em>Rights end</em> and <em>Max runs</em>, so rights can be loaded in bulk.</p>
        </section>

        <section id="campaigns">
            <h2>Promo campaigns</h2>
            <p>A campaign says: <em>run these promos, on these channels, between these dates</em>, for example the week before a premiere. Open <strong>Promos</strong> in the side rail.</p>
            <p>A campaign doesn't add breaks. It takes a share of the automatic promo slots the channel already has while it runs; the other slots keep rotating through the channel's Breaks list. So the channel needs breaks switched on and a promo interval set (Schedule &gt; <em>Gaps and breaks</em>).</p>
            <table>
                <tr><th style="width:180px">Setting</th><th>Notes</th></tr>
                <tr><td>Promos to run</td><td>One or more clips from the library. With several, they take turns. Each airs at its own length.</td></tr>
                <tr><td>Starts / Ends</td><td>In this site's time zone. A promo slot that begins inside these times can be taken by the campaign.</td></tr>
                <tr><td>How often</td><td>The share of promo slots the campaign takes: every slot, 3 of 4, every second, 1 of 4, or 1 of 10.</td></tr>
                <tr><td>Only between</td><td>Limits the campaign to part of the day, such as 6 PM to 11 PM. Leave both the same for all day.</td></tr>
                <tr><td>Channels</td><td>All channels, or the ones you tick.</td></tr>
                <tr><td>Promotes</td><td>Optional. The show or series the campaign is for. The list then shows when it next airs, to help you set the dates. It doesn't change where promos go.</td></tr>
            </table>
            <ul>
                <li>Campaigns that run at the same time take turns at the slots, then each applies its own share.</li>
                <li>The list shows how many plays are placed in the <strong>next 7 days</strong> and how many have <strong>aired</strong> (from the as-run record, so a day behind).</li>
                <li>Campaign promos appear in the guide grid, every feed, the as-run record and the MediaTailor export. The Schedule screen's list shows the Breaks-list promo in those slots, because the list shows one repeating block rather than particular dates.</li>
                <li><strong>Pause</strong> hands the slots back to the Breaks list at once. A promo deleted from the library is skipped by its campaigns; a campaign left with no promo is marked <em>No promo</em> and does nothing.</li>
                <li>Because campaign promos can be a different length from the promos they replace, programs after them can start a few seconds earlier or later than without the campaign.</li>
            </ul>
        </section>

        <section id="asrun">
            <h2>As-run record</h2>
            <p>The <strong>As-run</strong> screen keeps a permanent record of what aired, day by day, for 400 days.</p>
            <ol>
                <li><strong>Recorded automatically.</strong> Once a day has ended, its schedule is copied into the record as "aired as scheduled". Changing the schedule later doesn't change the record. Days are picked up by the nightly job and whenever you open the screen, going back 7 days.</li>
                <li><strong>Checked against a playout log (optional).</strong> Telemetry doesn't play video itself, so on its own it can't know that an item really aired. Import a CSV from your playout system and each scheduled item becomes <em>Aired</em> (with its real start and length) or <em>Missed</em>, and anything in the log that wasn't scheduled is added as <em>Not scheduled</em>.</li>
                <li><strong>Corrected by hand.</strong> Tick items and choose <em>Mark missed</em> or <em>Mark aired</em>.</li>
            </ol>
            <h3>The playout log</h3>
            <ul>
                <li>A CSV with a heading row. It needs a <strong>Title</strong> column and a start: either one <strong>Start</strong> column holding date and time, or a <strong>Date</strong> column and a <strong>Time</strong> column. <strong>Duration</strong> (seconds or HH:MM:SS) or <strong>End</strong> is optional.</li>
                <li>Times are read in this site's time zone unless a heading says UTC.</li>
                <li>A log entry matches the scheduled item with the same title whose start is closest, within the limit you choose (5 minutes by default).</li>
                <li>A start more than 30 seconds off, or a length more than 10 seconds off, is noted on the item.</li>
                <li>Only the hours the log covers are judged, so a log for one afternoon doesn't mark the morning missed. A log may cover several days.</li>
            </ul>
            <p><strong>Download as CSV</strong> gives the day (or the 30 days ending that day) with scheduled and actual times, status and campaign: the report to send an advertiser or keep for your records. <strong>Record this day again</strong> replaces a day's record from the schedule as it stands now, discarding any log matching for that day.</p>
        </section>

        <section id="mediatailor">
            <h2>AWS MediaTailor</h2>
            <p>Telemetry creates a MediaTailor <em>channel assembly</em> channel that plays your schedule. Telemetry never holds your AWS keys. Unless you save a publish endpoint (see <a href="#mt-endpoint">Publishing to an endpoint</a>), it never contacts AWS itself: it writes a script of AWS command-line calls, and you run that script on a computer that is signed in to AWS.</p>
            <ul>
                <li><strong>Connect</strong>: set up the AWS command line once and fill in the AWS MediaTailor box.</li>
                <li><strong>Publish</strong>: run the script. Run it again on a schedule to keep the channel fed.</li>
                <li><strong>Read back</strong>: the script prints the playback URL; a few commands show the channel's state and what is queued. Telemetry does not import anything from MediaTailor.</li>
            </ul>
            <h3>How the schedule maps to MediaTailor</h3>
            <table>
                <tr><th style="width:200px">In Telemetry</th><th>In MediaTailor</th></tr>
                <tr><td>Each server in your stream URLs</td><td>A source location</td></tr>
                <tr><td>Each video</td><td>A VOD source (HLS)</td></tr>
                <tr><td>Each scheduled program, promo or B-roll clip</td><td>A program with an exact start time, so the channel follows the guide</td></tr>
                <tr><td>An ad before an item</td><td>A pre-roll ad break on that item. The ad video plays as is, or MediaTailor ad insertion can replace it.</td></tr>
                <tr><td>Off-air time</td><td>The filler slate</td></tr>
                <tr><td>The channel</td><td>One LINEAR channel with one HLS output named <code>index</code></td></tr>
            </table>
            <h3>Before you start</h3>
            <ul>
                <li><strong>HLS only.</strong> Every video that should air must be an HLS playlist (<code>.m3u8</code>). Others are left out with a warning and the slate plays instead.</li>
                <li><strong>MediaTailor must be able to fetch the videos.</strong> The script creates plain source locations, so each playlist and its segments must be reachable over HTTPS without a login. For a private S3 bucket or tokens, add access settings to the source location in the AWS console after the first run.</li>
                <li><strong>Encode the videos alike.</strong> AWS expects every source in a channel to share the same renditions, segment length and codecs. Mixed encodes are the usual cause of players stalling between programs.</li>
                <li><strong>Durations must be real.</strong> MediaTailor uses each video's true length. Run <a href="#preflight">Pre-flight</a> and Library &gt; Verify all durations first.</li>
                <li><strong>A filler slate</strong>: one HLS video that plays when nothing is scheduled. Defaults to the first HLS video in B-roll.</li>
                <li><strong>AWS CLI version 2 and bash.</strong> Mac and Linux have bash. On Windows, run the script in Git Bash or WSL.</li>
                <li><strong>Cost.</strong> AWS bills a channel for as long as it runs. Check MediaTailor pricing for your region, and stop channels you aren't using.</li>
            </ul>
            <h3>One-time AWS setup</h3>
            <ol>
                <li>Install AWS CLI version 2 and check it with <code>aws --version</code>.</li>
                <li>In IAM, create a user or role used only for this, with the policy below and nothing else.</li>
                <li>Sign the computer in with <code>aws configure</code> (access key, secret key, region, <code>json</code>), then check with <code>aws sts get-caller-identity</code>.</li>
            </ol>
            <pre>{
  "Version": "2012-10-17",
  "Statement": [{
    "Sid": "TelemetryMediaTailor",
    "Effect": "Allow",
    "Action": [
      "mediatailor:CreateSourceLocation", "mediatailor:DescribeSourceLocation",
      "mediatailor:CreateVodSource", "mediatailor:DescribeVodSource",
      "mediatailor:CreateChannel", "mediatailor:DescribeChannel",
      "mediatailor:StartChannel", "mediatailor:StopChannel",
      "mediatailor:CreateProgram", "mediatailor:DeleteProgram",
      "mediatailor:GetChannelSchedule", "mediatailor:ListChannels",
      "mediatailor:GetChannelPolicy", "mediatailor:PutChannelPolicy"
    ],
    "Resource": "*"
  }]
}</pre>
            <div class="tm-note is-warn"><strong>Keep it narrow.</strong> Don't give this user IAM, S3 or other services. A scheduled job runs whatever script Telemetry returns, so the harm it could do is limited to what this user may do.</div>
            <h3>Settings (AWS MediaTailor box)</h3>
            <table>
                <tr><th style="width:180px">Setting</th><th>Notes</th></tr>
                <tr><td>Channel name, region</td><td>Identify the channel in AWS. Keep them the same to keep the same playback URL; change either and you get a new channel with a new URL.</td></tr>
                <tr><td>Tier</td><td>Basic or Standard, as offered by AWS.</td></tr>
                <tr><td>Filler slate</td><td>Plays whenever nothing is scheduled. Must be HLS. Defaults to the first HLS video in B-roll.</td></tr>
                <tr><td>Manifest window</td><td>Seconds of video listed in the live playlist (default 60).</td></tr>
                <tr><td>Schedule ahead</td><td>Hours of programs sent each time the script runs (default 48).</td></tr>
                <tr><td>Program limit</td><td>MediaTailor allows 400 programs per channel unless AWS has raised your quota.</td></tr>
                <tr><td>Ad markers</td><td>DATERANGE suits most players; SCTE-35 enhanced writes CUE-OUT/IN tags.</td></tr>
            </table>
            <p>Save, and check that the box's status line shows programs ready. If it says <em>Needs attention</em>, open it to see why.</p>
            <h3>Publishing the first time</h3>
            <p><strong>Save changes</strong>, then choose <strong>Export &gt; MediaTailor setup script</strong>. Put the file in a folder of its own and always run it from there.</p>
            <pre>bash mediatailor-&lt;channel&gt;.sh --dry-run            # print the AWS commands only; changes nothing
bash mediatailor-&lt;channel&gt;.sh                      # create or update the channel
bash mediatailor-&lt;channel&gt;.sh --public --start     # ...allow playback, and start it (a running channel is billed)</pre>
            <table>
                <tr><th style="width:180px">Option</th><th>What it does</th></tr>
                <tr><td><code>--dry-run</code></td><td>Prints the commands without running them. Do this first and read it.</td></tr>
                <tr><td><code>--public</code></td><td>Lets anyone with the playback URL watch. A new channel has no access policy, and players get <em>403 Forbidden</em> until it has one. This sets a policy that allows fetching the stream and nothing else. If the channel already has a policy, it is left as it is. Needed once per channel.</td></tr>
                <tr><td><code>--start</code></td><td>Starts the channel when done.</td></tr>
                <tr><td><code>--prune</code></td><td>Also replaces upcoming programs that changed (see <a href="#continuous">Keeping MediaTailor running</a>).</td></tr>
                <tr><td><code>--help</code></td><td>Shows these notes.</td></tr>
            </table>
            <p>The script prints the playback URL when it finishes, and tells you if the channel still has no policy or isn't started. It's safe to run again: anything that already exists is reused. Set <code>AWS_PROFILE</code> or <code>AWS_REGION</code> before the command to override the sign-in or region for one run.</p>
            <ul>
                <li>MediaTailor won't add a program less than 15 minutes before it starts; the script skips those, so the slate plays until the first accepted program.</li>
                <li>To restrict who can watch instead of using <code>--public</code>, set your own channel policy in the AWS console (Channels &gt; your channel &gt; Channel policy), usually with a CDN such as CloudFront in front.</li>
                <li>Changing tier, slate, manifest window or ad markers here does not alter a channel that already exists. Change those in the AWS console, or delete the channel and let the script recreate it (the playback URL changes).</li>
            </ul>
            <h3>Reading back from MediaTailor</h3>
            <p>Run these where the AWS CLI is signed in, with your own region and channel name.</p>
            <pre># playback URL
aws mediatailor describe-channel --region us-east-1 --channel-name NAME --query "Outputs[0].PlaybackUrl" --output text
# running or stopped
aws mediatailor describe-channel --region us-east-1 --channel-name NAME --query "ChannelState" --output text
# what is queued for the next 24 hours
aws mediatailor get-channel-schedule --region us-east-1 --channel-name NAME --duration-minutes 1440 \
  --query "ScheduleEntries[].[ApproximateStartTime,ProgramName,ApproximateDurationSeconds]" --output table
# stop the channel (stops the running charge)
aws mediatailor stop-channel --region us-east-1 --channel-name NAME</pre>
            <p>Paste the playback URL into <strong>Playback URL</strong> in the Channel box and save<?php if ( ! defined( 'TELEMETRY_DESKTOP' ) ) : ?>; with the channel set to public, <code>[telemetry_player]</code> then plays that stream on your website<?php endif; ?>. The <strong>Health</strong> screen shows how many programs are ready to send and when the script was last fetched.</p>
            <h3 id="mt-endpoint">Publishing to an endpoint (optional)</h3>
            <p>If you run a publishing endpoint in your AWS account (a small web service that takes a schedule and keeps the MediaTailor channel fed), the Publish window can send the schedule to it, with no script to run. Telemetry does not come with an endpoint. Without one, leave these settings empty and nothing changes.</p>
            <ol>
                <li>In <strong>Settings &gt; AWS MediaTailor</strong>, set <strong>Channel name in AWS</strong> to the channel the endpoint feeds, paste the <strong>Publish endpoint</strong> address (it starts with <code>https://</code>) and the <strong>Endpoint key</strong>, and save.</li>
                <li>On the Schedule screen choose <strong>Publish</strong>. The window now has a <em>Send to MediaTailor</em> part.</li>
                <li><strong>Check</strong> asks the endpoint to test the schedule. It changes nothing. Fix anything it reports.</li>
                <li><strong>Publish</strong> sends the schedule for real. The answer says what was accepted, or why it was refused.</li>
            </ol>
            <table>
                <tr><th style="width:240px">The window says</th><th>What it means</th></tr>
                <tr><td>The check passed: nothing was changed</td><td>The endpoint would accept this schedule.</td></tr>
                <tr><td>The endpoint accepted the schedule</td><td>Published. The lines below it say how many programs are new, already there or to be removed.</td></tr>
                <tr><td>The endpoint refused the schedule</td><td>Nothing was changed. The endpoint's reasons are listed.</td></tr>
                <tr><td>The endpoint refused the key</td><td>The key is wrong or was replaced. Paste the current one in Settings.</td></tr>
                <tr><td>The endpoint could not be reached</td><td>The address is wrong, or this computer is offline. After <strong>Publish</strong>, run <strong>Check</strong> to see whether the schedule arrived.</td></tr>
            </table>
            <ul>
                <li><strong>What is sent.</strong> The same plan as <strong>Export &gt; MediaTailor plan (JSON)</strong>, covering the hours in <em>Schedule ahead</em>, with the channel name. A schedule with errors (for example no filler slate) is not sent.</li>
                <li><strong>The key.</strong> It is kept on this computer with Telemetry's other settings, not encrypted, and is sent only to the address you saved, over HTTPS. It is never written into an export, the script, a backup or the activity log, and it is never shown again after you save it. Point the address at a different server and the key is forgotten until you type the new one.</li>
                <li><strong>It sends when you press Publish.</strong> Telemetry does not publish on a timer. Publish again before the hours in <em>Schedule ahead</em> run out, unless your endpoint keeps the channel fed by itself.</li>
                <li>Every publish is recorded in the activity log on the <strong>Health</strong> screen.</li>
            </ul>
        </section>

        <section id="continuous">
            <h2>Keeping MediaTailor running</h2>
            <p>A MediaTailor channel plays each program once, so it needs new programs added regularly. Telemetry handles that without changing the playback URL:</p>
            <ul>
                <li><strong>Rolling schedule.</strong> Each export covers the next <em>Schedule ahead</em> hours (or the first ones, before the start date), regardless of <em>Days in guide</em>.</li>
                <li><strong>No duplicates.</strong> Program names come from the title and start time, so a new run only adds what's missing.</li>
                <li><strong>Cleanup.</strong> Each run removes programs that aired more than an hour ago. The script remembers what it created in a file named <code>.telemetry-&lt;channel&gt;-programs</code> next to it, so always run it from the same folder.</li>
                <li><strong>Edits.</strong> With <code>--prune</code>, upcoming programs that changed are replaced. It never touches what's on air, anything starting within 15 minutes, or programs Telemetry didn't create. So an edit takes effect from the first program starting more than 15 minutes after the run.</li>
                <li><strong>No overlap.</strong> A run that starts while another is still going skips itself.</li>
            </ul>
            <h3>Run it on a schedule</h3>
            <p>The <strong>Keep MediaTailor up to date</strong> box gives you a permanent link to the latest script and two commands to copy: one to run now, and a crontab line that runs every 6 hours and writes to <code>mediatailor.log</code>. Add the line with <code>crontab -e</code> on a computer or server that's signed in to the AWS CLI. If cron can't find <code>aws</code>, put <code>PATH=/usr/local/bin:/usr/bin:/bin</code> on the first line of the crontab. On Windows, use Task Scheduler to run the "Run now" command through Git Bash or WSL.</p>
            <p>Keep <em>Schedule ahead</em> longer than the time between runs, so the channel never runs out. With the default 48 hours and a run every 6 hours, there's always at least 42 hours scheduled.</p>
<?php if ( defined( 'TELEMETRY_DESKTOP' ) ) : ?>
            <div class="tm-note is-warn"><strong>Desktop app.</strong> The script link starts with <code>http://127.0.0.1</code>, so the scheduled command only works on this computer and only while Telemetry is open. To feed a channel from a server around the clock, download the script from the Export menu and copy it to the server after each change, or use the WordPress plugin.</div>
<?php endif; ?>
            <div class="tm-note is-warn"><strong>Security.</strong> The link contains the channel's feed secret, and the scheduled job runs whatever script it returns with the AWS credentials on that computer. Keep the crontab private and use the MediaTailor-only user above. <em>Create new links</em> replaces every link for the channel; update the crontab line afterwards.</div>
            <h3>MediaTailor problems</h3>
            <table>
                <tr><th style="width:260px">What you see</th><th>Likely cause and fix</th></tr>
                <tr><td>"The AWS CLI isn't installed" or "isn't signed in"</td><td>Install AWS CLI v2 and run <code>aws configure</code>. Cron runs as a specific user: sign that user in, and add the <code>PATH=</code> line.</td></tr>
                <tr><td>AccessDenied on a command</td><td>The IAM policy is missing that action.</td></tr>
                <tr><td>Playback URL returns 403</td><td>No channel policy. Run the script once with <code>--public</code>, or set your own policy.</td></tr>
                <tr><td>Playback URL returns 404 or an empty playlist</td><td>The channel isn't started, or nothing is queued and the slate can't be fetched.</td></tr>
                <tr><td>The slate plays instead of a program</td><td>The video isn't HLS, MediaTailor can't reach it, or it was added less than 15 minutes before its start.</td></tr>
                <tr><td>Programs drift or cut off early</td><td>A video's real length differs from Telemetry's. Run Pre-flight and Verify all durations.</td></tr>
                <tr><td>Stalls between programs</td><td>The sources are encoded differently. Re-encode to one set of renditions and segment length.</td></tr>
                <tr><td>Programs skipped for the limit</td><td>Lower Schedule ahead, run more often, or ask AWS for a higher quota and raise Program limit to match.</td></tr>
                <tr><td>Edits don't show up</td><td>Run with <code>--prune</code>. Changes inside the next 15 minutes can't be applied.</td></tr>
                <tr><td>Old programs are never removed</td><td>The script was run from a different folder and lost its tracking file. Run it from the original folder.</td></tr>
                <tr><td>Health says the script was never fetched</td><td>The scheduled job isn't running, or its link was replaced by <em>Create new links</em>.</td></tr>
            </table>
        </section>

        <section id="trouble">
            <h2>Troubleshooting</h2>
            <details><summary>The screen looks like an older version after an update</summary><div><p>Reload with <kbd>Ctrl</kbd>+<kbd>Shift</kbd>+<kbd>R</kbd> (<kbd>Cmd</kbd>+<kbd>Shift</kbd>+<kbd>R</kbd> on a Mac). If you use a caching plugin or a CDN, purge it once.</p></div></details>
            <details><summary>The block status is red, or rows are red</summary><div><p>The sequence runs past the block or past a locked item. Shorten the sequence, move the lock later, or lengthen the block. Red rows are cut at the locked time.</p></div></details>
            <details><summary>The guide and the stream drift apart</summary><div><p>Usually a video's real length differs from its scheduled duration. Run pre-flight and use <em>Use all video lengths</em> (or <em>Use video length</em> on single rows), then save. Items without a stream URL also cause drift.</p></div></details>
            <details><summary>The Guide grid says nothing is scheduled</summary><div><p>The date is before the channel's start date. Change the start date in the channel's <em>Schedule</em> settings.</p></div></details>
            <details><summary>The MediaTailor box says it needs attention</summary><div><p>It needs a filler slate: add an HLS video to B-roll or choose a slate. It also needs at least one HLS item in the schedule.</p></div></details>
            <details><summary>The script says the channel is full</summary><div><p>The channel reached its program limit. Lower <em>Schedule ahead</em>, make sure the script runs from the same folder each time (so it can remove aired programs), or ask AWS for a higher quota and raise the program limit.</p></div></details>
            <details><summary>Cron runs, but nothing changes</summary><div><p>Cron often can't find the <code>aws</code> command. Add <code>PATH=/usr/local/bin:/usr/bin:/bin</code> as the first line of the crontab, and check <code>mediatailor.log</code> in the script's folder.</p></div></details>
            <details><summary>A stream URL fails pre-flight but plays in my browser</summary><div><p><?php echo defined( 'TELEMETRY_DESKTOP' ) ? 'Pre-flight checks the address from Telemetry itself, not from your browser. The video server may block it, or the address may be private. Addresses on internal networks can&#8217;t be checked.' : 'Pre-flight checks from your WordPress server. The video server may block it, or the address may be private. Addresses on internal networks can&#8217;t be checked from WordPress.'; ?></p></div></details>
        </section>

        <section id="glossary">
            <h2>Glossary</h2>
            <table>
                <tr><td style="width:180px"><strong>Block</strong></td><td>A stretch of time the sequence plays in, repeated back to back.</td></tr>
                <tr><td><strong>B-roll</strong></td><td>Filler video used for gaps and block ends.</td></tr>
                <tr><td><strong>Break</strong></td><td>A promo or ad that plays straight after a program.</td></tr>
                <tr><td><strong>Custom day</strong></td><td>A date with its own layout from the Day editor. It replaces the regular schedule for that date only.</td></tr>
                <tr><td><strong>EPG, XMLTV</strong></td><td>Electronic program guide, and the standard file format for it.</td></tr>
                <tr><td><strong>Filler slate</strong></td><td>The video MediaTailor plays when nothing is scheduled.</td></tr>
                <tr><td><strong>HLS, .m3u8</strong></td><td>The streaming format MediaTailor uses; a playlist of short video segments.</td></tr>
                <tr><td><strong>Locked item</strong></td><td>A sequence item pinned to a start time.</td></tr>
                <tr><td><strong>Playback URL</strong></td><td>The address viewers' players load to watch the MediaTailor channel.</td></tr>
                <tr><td><strong>Pre-roll</strong></td><td>An ad break at the start of a program.</td></tr>
            </table>
        </section>
    </article>
</div>
<?php telemetry_app_close(); ?>
