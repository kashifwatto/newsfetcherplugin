<?php
/**
 * Plugin Name: AI BBC News Importer 
 * Description: Fetches ONE latest BBC news article, rewrites using OpenRouter, and publishes it via admin action.
 * Version: 1.0
 * Author: Muhammad Kashif
 */

if (!defined('ABSPATH'))
    exit; // Security: no direct access

/**
 * Step 1 — Add admin menu page
 */
add_action('admin_menu', function () {
    add_menu_page(
        'AI BBC Importer',          // Page title
        'AI BBC Importer',          // Menu title
        'manage_options',           // Capability
        'ai-bbc-importer',          // Slug
        'ai_bbc_importer_page',     // Callback function
        'dashicons-rss',            // Icon
        90                          // Position
    );
});

/**
 * Step 2 — Admin page content
 */
function ai_bbc_importer_page()
{
    // 🔹 Handle form submission
    if (isset($_POST['ai_bbc_save_settings'])) {
        // Save API key securely
        $api_key = sanitize_text_field($_POST['ai_bbc_api_key']);
        update_option('ai_bbc_api_key', $api_key);
        echo '<div class="updated"><p><strong>✅ Settings saved successfully.</strong></p></div>';
    }

    if (isset($_POST['ai_bbc_fetch'])) {
        // Run import function (manual trigger)
        ai_bbc_fetch_and_publish_posts();
        echo '<div class="updated"><p><strong>🚀 Fetching BBC articles started in background...</strong></p></div>';
    }

    // 🔹 Get stored API key
    $stored_api_key = esc_attr(get_option('ai_bbc_api_key', ''));
    ?>

    <div class="wrap">
        <h1>AI BBC News Importer</h1>
        <p>Automatically fetches BBC news, rewrites it using your OpenAI API, and publishes it as posts.</p>

        <form method="post" style="margin-bottom: 30px;">
            <h2>🔑 OpenRouter Settings</h2>
            <label for="ai_bbc_api_key"><strong>OpenRouter API Key:</strong></label><br>
            <input type="text" name="ai_bbc_api_key" id="ai_bbc_api_key"
                   value="<?php echo $stored_api_key; ?>" 
                   style="width: 400px;" placeholder="sk-xxxxxxxxxxxxxxxxxxxxxxxx">
            <?php submit_button('Save Settings', 'secondary', 'ai_bbc_save_settings', false); ?>
        </form>

        <hr>

        <form method="post">
            <h2>📰 Manual Import</h2>
            <p>Click below to fetch and process the 8 most recent BBC news articles immediately.</p>
            <?php submit_button('Fetch Posts Now', 'primary', 'ai_bbc_fetch'); ?>
        </form>

        <p><em>Note: The process can take time. Please wait....  </em></p>
    </div>

    <?php
}


/**
 * Step 3 — Main process: Fetch → Scrape → Rewrite → Publish
 */
function ai_bbc_fetch_and_publish_posts() {

    // --- Step 3.1: Fetch BBC RSS feed ---
    require_once ABSPATH . WPINC . '/feed.php';
    $rss = fetch_feed('https://feeds.bbci.co.uk/news/rss.xml');

    if (is_wp_error($rss)) {
        error_log('[AI BBC] RSS Fetch Error');
        return;
    }

    // ✅ Fetch the 8 most recent items
    $items = $rss->get_items(0, 8);
    if (empty($items)) {
        error_log('[AI BBC] No items found in feed.');
        return;
    }

    // ✅ Process each item
    foreach ($items as $index => $item) {

        $title = $item->get_title();
        $link  = $item->get_link();
        $desc  = wp_strip_all_tags($item->get_description());

        // --- Step 3.2: Try to get image ---
        $image = '';
        $enclosure = $item->get_enclosure();
        if ($enclosure && $enclosure->get_link()) {
            $image = $enclosure->get_link();
        } else {
            $media_tags = $item->get_item_tags('http://search.yahoo.com/mrss/', 'thumbnail');
            if (isset($media_tags[0]['attribs']['']['url'])) {
                $image = $media_tags[0]['attribs']['']['url'];
            }
        }

        // ✅ Improve image quality (BBC thumbnails are small)
        if (strpos($image, 'ichef.bbci.co.uk') !== false) {
            $image = preg_replace('/\/\d{2,4}\//', '/1024/', $image);
        }

        // --- Step 3.3: Scrape full article content ---
        $content = ai_bbc_scrape_full_content($link);
        if (!$content) $content = $desc;

        // --- Step 3.4: Rewrite using OpenAI ---
        $rewritten = ai_bbc_rewrite_with_openai($title, $content);

        // --- Step 3.5: Publish post with featured image ---
        ai_bbc_publish_post($title, $rewritten, $image);

        // --- Step 3.6: Logging ---
        error_log("[AI BBC] Imported #".($index + 1).": {$title}");
        
        // Small delay between requests to avoid API throttling
        sleep(3);
    }

    error_log('[AI BBC] ✅ Successfully imported the latest 8 BBC news articles.');
}


/**
 * Step 4 — Scraper: Extract paragraphs from BBC article
 */
function ai_bbc_scrape_full_content($url)
{
    $response = wp_remote_get($url);
    if (is_wp_error($response))
        return '';

    $html = wp_remote_retrieve_body($response);
    libxml_use_internal_errors(true);

    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $xpath = new DOMXPath($dom);

    // Try multiple patterns (BBC changes structure sometimes)
    $paragraphs = $xpath->query('//article//p | //div[@data-component="text-block"]/p | //main//p');

    $content = '';
    for ($i = 0; $i < min(8, $paragraphs->length); $i++) {
        $content .= '<p>' . trim($paragraphs->item($i)->textContent) . '</p>';
    }

    return $content;
}

/**
 * Step 5 — OpenAI Rewriting
 */
function ai_bbc_rewrite_with_openai($title, $content)
{
    // --- Add your OpenAI API key here ---
    $api_key = get_option('ai_bbc_api_key');
    if (!$api_key)
        return $content;

    $prompt = "Rewrite the following BBC News article in clear, journalistic English for a general audience. 
    Keep the facts the same, but make it sound natural and professional. 
    Do not include any AI instructions, meta descriptions, or extra formatting like 'Of course' or '### Title'.
    Only return the rewritten article body with normal paragraphs.\n\nTitle: {$title}\n\nContent:\n{$content}";

    $response = wp_remote_post('https://openrouter.ai/api/v1/chat/completions', [
        'headers' => [
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json',
        ],
        'body' => json_encode([
            'model' => 'deepseek/deepseek-chat-v3.1', // free/cheap model
            'messages' => [['role' => 'user', 'content' => $prompt]],
        ]),
        'timeout' => 25, // ⏰ Increase timeout to 25 seconds

    ]);
    error_log(json_encode($response));
    if (is_wp_error($response))
        return $content;
    $body = json_decode(wp_remote_retrieve_body($response), true);
    $rewritten = $body['choices'][0]['message']['content'] ?? $plain_content;

    // 🧹 Clean up: remove markdown and excess whitespace
    $rewritten = preg_replace('/[*#_`>]+/', '', $rewritten);
    $rewritten = trim(preg_replace('/\s+/', ' ', $rewritten));

    // ✅ Convert newlines or sentences into proper <p> tags
    $paragraphs = preg_split('/\r\n|\r|\n|(?<=[.!?])\s+(?=[A-Z])/', $rewritten);
    $final_html = '';
    foreach ($paragraphs as $p) {
        $p = trim($p);
        if (!empty($p)) {
            $final_html .= '<p>' . esc_html($p) . '</p>';
        }
    }

    return $final_html;
}

/**
 * Step 6 — Publish new post
 */
function ai_bbc_publish_post($title, $content, $image_url)
{
    // Avoid duplicates
    if (get_page_by_title($title, OBJECT, 'post')) {
        error_log("[AI BBC] Skipped duplicate: {$title}");
        return;
    }

    // // Ensure category exists
    // $cat = get_term_by('name', 'BBC News', 'category');
    // if ( ! $cat ) {
    //     $cat = wp_insert_term('BBC News', 'category');
    // }
    // $cat_id = is_array($cat) ? $cat['term_id'] : $cat->term_id;

    // Insert post
    // return;
    $post_id = wp_insert_post([
        'post_title' => wp_strip_all_tags($title),
        'post_content' => $content,
        'post_status' => 'publish',
        // 'post_category'=> [$cat_id],
    ]);
    if (is_wp_error($post_id)) {
        error_log("[AI BBC] Failed to create post for {$title}");
        return;
    }

    // ✅ If an image URL exists, set it as featured image
    if (!empty($image_url)) {
        if (strpos($image_url, 'ichef.bbci.co.uk') !== false) {
            $image = preg_replace('/\/\d{2,4}\//', '/1024/', $image_url);
        }
        ai_bbc_set_featured_image($post_id, $image);
    }

    error_log("[AI BBC] Post created successfully with ID {$post_id}");



}

function ai_bbc_set_featured_image($post_id, $image_url)
{
    // Fetch the image bytes
    $response = wp_remote_get($image_url);
    if (is_wp_error($response)) {
        error_log("[AI BBC] Image download failed: {$image_url}");
        return;
    }

    $image_data = wp_remote_retrieve_body($response);
    if (empty($image_data)) {
        error_log("[AI BBC] Image body empty for: {$image_url}");
        return;
    }

    // Prepare filename
    $filename = basename(parse_url($image_url, PHP_URL_PATH));

    // Upload it to the uploads folder
    $upload = wp_upload_bits($filename, null, $image_data);
    if ($upload['error']) {
        error_log("[AI BBC] Upload failed: {$upload['error']}");
        return;
    }

    // Create attachment post
    $wp_filetype = wp_check_filetype($filename, null);
    $attachment = [
        'post_mime_type' => $wp_filetype['type'],
        'post_title' => sanitize_file_name($filename),
        'post_content' => '',
        'post_status' => 'inherit'
    ];

    $attach_id = wp_insert_attachment($attachment, $upload['file'], $post_id);

    // Generate and update attachment metadata
    require_once(ABSPATH . 'wp-admin/includes/image.php');
    $attach_data = wp_generate_attachment_metadata($attach_id, $upload['file']);
    wp_update_attachment_metadata($attach_id, $attach_data);

    // ✅ Set as featured image
    set_post_thumbnail($post_id, $attach_id);

    error_log("[AI BBC] Featured image set for Post ID {$post_id}");
}

