<?php
// Publish batch-2 posts. Run: wp eval-file publish.php <dir>
$dir = $args[0] ?? '/tmp/b2';
$files = ['b2-1-xlookup-vs-vlookup','b2-2-sql-interview-questions','b2-3-data-analyst-resume','b2-4-python-for-data-analysis','b2-5-chatgpt-for-excel'];
foreach ($files as $f) {
    $meta = json_decode(file_get_contents("$dir/$f.json"), true);
    $body = file_get_contents("$dir/$f.html");
    if (!$meta || !$body) { echo "MISSING $f\n"; continue; }
    $existing = get_page_by_path($meta['slug'], OBJECT, 'post');
    if ($existing) { echo "EXISTS {$meta['slug']} id={$existing->ID}\n"; continue; }
    $cat = get_category_by_slug(sanitize_title($meta['category']));
    if (!$cat) { $cid = wp_create_category($meta['category']); } else { $cid = $cat->term_id; }
    $pid = wp_insert_post([
        'post_title' => $meta['title'],
        'post_name' => $meta['slug'],
        'post_content' => $body,
        'post_excerpt' => $meta['excerpt'],
        'post_status' => 'publish',
        'post_author' => 1,
        'post_category' => [$cid],
        'tags_input' => $meta['tags'],
    ]);
    if (is_wp_error($pid)) { echo "ERR $f: ".$pid->get_error_message()."\n"; continue; }
    update_post_meta($pid, '_sv_seo_title', $meta['seo_title']);
    update_post_meta($pid, '_sv_seo_description', $meta['seo_description']);
    update_post_meta($pid, '_sv_seo_keyphrase', $meta['keyphrase']);
    // featured image
    $img = "$dir/images/$f.webp";
    if (file_exists($img)) {
        $up = wp_upload_bits("$f.webp", null, file_get_contents($img));
        if (!$up['error']) {
            $att = wp_insert_attachment(['post_mime_type'=>'image/webp','post_title'=>$meta['title'],'post_status'=>'inherit'], $up['file'], $pid);
            require_once ABSPATH.'wp-admin/includes/image.php';
            wp_update_attachment_metadata($att, wp_generate_attachment_metadata($att, $up['file']));
            update_post_meta($att, '_wp_attachment_image_alt', $meta['alt']);
            set_post_thumbnail($pid, $att);
        }
    }
    echo "PUBLISHED $f id=$pid url=".get_permalink($pid)." words=".str_word_count(wp_strip_all_tags($body))."\n";
}
