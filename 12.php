<?php
/**
 * Plugin Name: Custom Title Manager
 * Description: مدیریت جداگانه‌ی SEO Title (<title>)، H1 و Meta Description بر اساس URL؛ هماهنگ با Rank Math و Yoast + گزینه‌ی اختیاری تغییر post_title در دیتابیس + ایمپورت/اکسپورت CSV (Excel-friendly).
 * Version:     1.4.0
 * Author:      Your Name
 * Text Domain: custom-title-manager
 */

if (!defined('ABSPATH')) exit;

final class CTM_Custom_Title_Manager {
    // array( path => array('seo' => '...', 'h1' => '...', 'desc' => '...') )
    const OPTION_KEY_MAP      = 'ctm_url_title_map';
    // array('update_db' => 0/1)
    const OPTION_KEY_SETTINGS = 'ctm_settings';
    const META_ORIG_TITLE     = '_ctm_original_title';

    public function __construct() {
        // Admin UI
        add_action('admin_menu', [$this, 'add_admin_page']);
        add_action('admin_init', [$this, 'handle_form_submissions']);

        // Export/Import handlers
        add_action('admin_post_ctm_export_csv', [$this, 'handle_export_csv']);
        add_action('admin_post_ctm_import_csv', [$this, 'handle_import_csv']);

        // Frontend: WP core
        add_filter('pre_get_document_title', [$this, 'filter_document_title'], 99);
        add_filter('the_title',               [$this, 'filter_the_title'], 20, 2);

        // Frontend: SEO plugins – titles & descriptions
        add_filter('rank_math/frontend/title',       [$this, 'filter_document_title'], 99);
        add_filter('wpseo_title',                    [$this, 'filter_document_title'], 99);
        add_filter('rank_math/frontend/description', [$this, 'filter_meta_description'], 99);
        add_filter('wpseo_metadesc',                 [$this, 'filter_meta_description'], 99);

        // If no SEO plugin is active, inject <meta name="description"> ourselves
        if ( !defined('WPSEO_VERSION') && !defined('RANK_MATH_VERSION') ) {
            add_action('wp_head', [$this, 'inject_meta_description_if_any'], 3);
        }

        // Admin notices via transient (for redirects after import/export)
        add_action('admin_notices', function () {
            if (!current_user_can('manage_options')) return;
            $msg = get_transient('ctm_admin_notice_msg');
            $cls = get_transient('ctm_admin_notice_cls');
            if ($msg) {
                delete_transient('ctm_admin_notice_msg');
                delete_transient('ctm_admin_notice_cls');
                echo '<div class="notice ' . esc_attr($cls ?: 'notice-info') . ' is-dismissible"><p>' . wp_kses_post($msg) . '</p></div>';
            }
        });
    }

    /* ===================== Admin UI ===================== */

    public function add_admin_page() {
        add_menu_page(
            __('Custom Titles', 'custom-title-manager'),
            __('Custom Titles', 'custom-title-manager'),
            'manage_options',
            'ctm-custom-titles',
            [$this, 'render_admin_page'],
            'dashicons-edit',
            81
        );
    }

    public function render_admin_page() {
        if (!current_user_can('manage_options')) return;

        $map      = $this->get_map();
        $settings = $this->get_settings();
        $update_db_checked = !empty($settings['update_db']) ? 'checked' : '';
        ?>
        <div class="wrap">
            <h1><?php _e('Custom Title Manager', 'custom-title-manager'); ?></h1>

            <!-- Add / Update -->
            <h2 class="title"><?php _e('Add / Update a Title', 'custom-title-manager'); ?></h2>
            <form method="post" action="">
                <?php wp_nonce_field('ctm_add_mapping', 'ctm_nonce'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="ctm_url"><?php _e('Page URL', 'custom-title-manager'); ?></label></th>
                        <td>
                            <input type="url" id="ctm_url" name="ctm_url" class="regular-text ltr" placeholder="<?php echo esc_attr(home_url('/sample-page/')); ?>" required>
                            <p class="description"><?php echo esc_html__('Must be a URL from this site.', 'custom-title-manager'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="ctm_seo_title">
                                <?php echo esc_html__('SEO Title', 'custom-title-manager'); ?> <code>&lt;title&gt;</code>
                            </label>
                        </th>
                        <td>
                            <input type="text" id="ctm_seo_title" name="ctm_seo_title" class="regular-text" placeholder="<?php echo esc_attr__('Leave empty to not change', 'custom-title-manager'); ?>">
                            <p class="description">
                                <?php echo esc_html__('Affects browser', 'custom-title-manager'); ?> <code>&lt;title&gt;</code>
                                <?php echo esc_html__('and Rank Math / Yoast meta title.', 'custom-title-manager'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ctm_h1_title"><?php echo esc_html__('H1 Title (on-page)', 'custom-title-manager'); ?></label></th>
                        <td>
                            <input type="text" id="ctm_h1_title" name="ctm_h1_title" class="regular-text" placeholder="<?php echo esc_attr__('Leave empty to not change', 'custom-title-manager'); ?>">
                            <p class="description">
                                <?php echo esc_html__('Affects on-page H1 via the_title filter. If "Update database" is enabled, post_title will be updated too.', 'custom-title-manager'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ctm_meta_desc"><?php echo esc_html__('Meta Description', 'custom-title-manager'); ?></label></th>
                        <td>
                            <textarea id="ctm_meta_desc" name="ctm_meta_desc" class="large-text" rows="3" placeholder="<?php echo esc_attr__('Leave empty to not change', 'custom-title-manager'); ?>"></textarea>
                            <p class="description">
                                <?php echo esc_html__('Affects the SEO meta description. Synced with Rank Math / Yoast; if no SEO plugin is active, a <meta name="description"> tag will be output.', 'custom-title-manager'); ?>
                            </p>
                        </td>
                    </tr>
                </table>
                <p><button type="submit" name="ctm_action" value="add" class="button button-primary"><?php _e('Save', 'custom-title-manager'); ?></button></p>
            </form>

            <hr>

            <!-- Settings -->
            <h2 class="title"><?php _e('Settings', 'custom-title-manager'); ?></h2>
            <form method="post" action="">
                <?php wp_nonce_field('ctm_save_settings', 'ctm_nonce'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php echo esc_html__('Update Database (post_title)', 'custom-title-manager'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="ctm_update_db" value="1" <?php echo $update_db_checked; ?> />
                                <?php echo esc_html__('When saving/importing H1, also update the actual post_title. Original title is backed up and restored on delete.', 'custom-title-manager'); ?>
                            </label>
                        </td>
                    </tr>
                </table>
                <p><button type="submit" name="ctm_action" value="save_settings" class="button button-secondary"><?php _e('Save Settings', 'custom-title-manager'); ?></button></p>
            </form>

            <hr>

            <!-- Import CSV -->
            <h2 class="title"><?php _e('Import (CSV - Excel friendly)', 'custom-title-manager'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data">
                <?php wp_nonce_field('ctm_import_csv', 'ctm_nonce'); ?>
                <input type="hidden" name="action" value="ctm_import_csv">
                <p class="description">
                    <?php echo esc_html__('CSV headers:', 'custom-title-manager'); ?>
                    <code>url</code>, <code>seo_title</code>, <code>h1_title</code>, <code>meta_description</code>
                    <?php echo esc_html__('(comma, semicolon or Tab separated). Backward compatible with older columns like "new_title".', 'custom-title-manager'); ?>
                </p>
                <p><input type="file" name="ctm_csv" accept=".csv,text/csv" required></p>
                <p><button type="submit" class="button button-primary"><?php _e('Import CSV', 'custom-title-manager'); ?></button></p>
            </form>

            <!-- Export CSV -->
            <h2 class="title"><?php _e('Export (CSV - Excel friendly)', 'custom-title-manager'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('ctm_export_csv', 'ctm_nonce'); ?>
                <input type="hidden" name="action" value="ctm_export_csv">
                <p><button type="submit" class="button"><?php _e('Download CSV', 'custom-title-manager'); ?></button></p>
            </form>

            <hr>

            <!-- Existing Mappings -->
            <h2 class="title"><?php _e('Existing Mappings', 'custom-title-manager'); ?></h2>
            <?php if (empty($map)): ?>
                <p><?php _e('No custom titles yet.', 'custom-title-manager'); ?></p>
            <?php else: ?>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th><?php _e('URL (Path)', 'custom-title-manager'); ?></th>
                            <th><?php _e('SEO Title', 'custom-title-manager'); ?></th>
                            <th><?php _e('H1 Title', 'custom-title-manager'); ?></th>
                            <th><?php _e('Meta Description', 'custom-title-manager'); ?></th>
                            <th><?php _e('Actions', 'custom-title-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($map as $path => $pair): ?>
                            <tr>
                                <td>
                                    <code><?php echo esc_html($path); ?></code><br>
                                    <a href="<?php echo esc_url(home_url($path)); ?>" target="_blank" rel="noopener"><?php _e('View', 'custom-title-manager'); ?></a>
                                </td>
                                <td><?php echo esc_html($pair['seo']  ?? ''); ?></td>
                                <td><?php echo esc_html($pair['h1']   ?? ''); ?></td>
                                <td><?php echo esc_html($pair['desc'] ?? ''); ?></td>
                                <td>
                                    <form method="post" style="display:inline">
                                        <?php wp_nonce_field('ctm_delete_mapping', 'ctm_nonce'); ?>
                                        <input type="hidden" name="ctm_path" value="<?php echo esc_attr($path); ?>">
                                        <button type="submit" name="ctm_action" value="delete" class="button button-link-delete" onclick="return confirm('<?php echo esc_attr(__('Delete this mapping?', 'custom-title-manager')); ?>')">
                                            <?php _e('Delete', 'custom-title-manager'); ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    public function handle_form_submissions() {
        if (!current_user_can('manage_options')) return;
        if (empty($_POST['ctm_action'])) return;

        $action = sanitize_text_field($_POST['ctm_action']);

        // Save settings
        if ($action === 'save_settings' && check_admin_referer('ctm_save_settings', 'ctm_nonce')) {
            $settings = $this->get_settings();
            $settings['update_db'] = !empty($_POST['ctm_update_db']) ? 1 : 0;
            $this->save_settings($settings);
            $this->admin_notice_success(__('Settings saved.', 'custom-title-manager'));
            return;
        }

        // Add/update single mapping
        if ($action === 'add' && check_admin_referer('ctm_add_mapping', 'ctm_nonce')) {
            $url      = isset($_POST['ctm_url'])        ? esc_url_raw(trim($_POST['ctm_url'])) : '';
            $seoTitle = isset($_POST['ctm_seo_title'])  ? $this->sanitize_text_input($_POST['ctm_seo_title']) : '';
            $h1Title  = isset($_POST['ctm_h1_title'])   ? $this->sanitize_text_input($_POST['ctm_h1_title'])  : '';
            $desc     = isset($_POST['ctm_meta_desc'])  ? $this->sanitize_text_input($_POST['ctm_meta_desc']) : '';

            if ($url) {
                $path = $this->normalize_to_relative_path($url);
                if ($path !== null) {
                    $map = $this->get_map();
                    if ($seoTitle === '' && $h1Title === '' && $desc === '') {
                        $this->admin_notice_error(__('Nothing to save. Provide SEO Title and/or H1 and/or Meta Description.', 'custom-title-manager'));
                        return;
                    }

                    $map[$path] = [
                        'seo'  => $seoTitle !== '' ? $seoTitle : ($map[$path]['seo']  ?? ''),
                        'h1'   => $h1Title  !== '' ? $h1Title  : ($map[$path]['h1']   ?? ''),
                        'desc' => $desc     !== '' ? $desc     : ($map[$path]['desc'] ?? ''),
                    ];
                    $this->save_map($map);
                    $this->admin_notice_success(sprintf(__('Saved mapping for %s', 'custom-title-manager'), '<code>' . esc_html($path) . '</code>'));

                    $post_id = url_to_postid($url);
                    if ($post_id) {
                        // Sync SEO title & meta description to SEO plugin metas
                        if ($map[$path]['seo'] !== '')  $this->sync_seo_title_meta($post_id, $map[$path]['seo']);
                        if ($map[$path]['desc'] !== '') $this->sync_meta_description($post_id, $map[$path]['desc']);

                        // Optionally update DB H1 (post_title)
                        $settings = $this->get_settings();
                        if (!empty($settings['update_db']) && $map[$path]['h1'] !== '') {
                            $this->update_post_title_with_backup($post_id, $map[$path]['h1']);
                        }
                    }
                } else {
                    $this->admin_notice_error(__('Invalid URL for this site.', 'custom-title-manager'));
                }
            } else {
                $this->admin_notice_error(__('Please provide URL.', 'custom-title-manager'));
            }
        }

        // Delete mapping (+ restore original title if possible)
        if ($action === 'delete' && check_admin_referer('ctm_delete_mapping', 'ctm_nonce')) {
            $path = isset($_POST['ctm_path']) ? sanitize_text_field($_POST['ctm_path']) : '';
            if ($path) {
                $map = $this->get_map();
                if (isset($map[$path])) {
                    $pair = $map[$path];
                    unset($map[$path]);
                    $this->save_map($map);

                    // Restore DB post_title only if we changed it (H1) and setting is enabled
                    $settings = $this->get_settings();
                    if (!empty($settings['update_db']) && !empty($pair['h1'])) {
                        $url     = home_url($path);
                        $post_id = url_to_postid($url);
                        if ($post_id) {
                            $this->maybe_restore_original_title($post_id, $pair['h1']);
                        }
                    }

                    $this->admin_notice_success(sprintf(__('Deleted mapping for %s', 'custom-title-manager'), '<code>' . esc_html($path) . '</code>'));
                }
            }
        }
    }

    /* ===================== Export / Import ===================== */

    public function handle_export_csv() {
        if (!current_user_can('manage_options')) wp_die('Forbidden', 403);
        if (!check_admin_referer('ctm_export_csv', 'ctm_nonce')) wp_die('Invalid nonce', 400);

        $map = $this->get_map();

        $filename = 'custom-titles-' . date('Ymd-His') . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="'.$filename.'"');

        echo "\xEF\xBB\xBF"; // BOM for Excel

        $out = fopen('php://output', 'w');
        fputcsv($out, ['url', 'seo_title', 'h1_title', 'meta_description']);
        foreach ($map as $path => $pair) {
            fputcsv($out, [
                home_url($path),
                $pair['seo']  ?? '',
                $pair['h1']   ?? '',
                $pair['desc'] ?? ''
            ]);
        }
        fclose($out);
        exit;
    }

    public function handle_import_csv() {
        if (!current_user_can('manage_options')) wp_die('Forbidden', 403);
        if (!check_admin_referer('ctm_import_csv', 'ctm_nonce')) wp_die('Invalid nonce', 400);

        if (empty($_FILES['ctm_csv']['tmp_name'])) {
            $this->redirect_with_admin_notice('error', __('No file uploaded.', 'custom-title-manager'));
        }

        $tmp = $_FILES['ctm_csv']['tmp_name'];
        if (!is_uploaded_file($tmp)) {
            $this->redirect_with_admin_notice('error', __('Upload failed.', 'custom-title-manager'));
        }

        $fh = fopen($tmp, 'r');
        if (!$fh) $this->redirect_with_admin_notice('error', __('Cannot open uploaded file.', 'custom-title-manager'));

        // Read whole file for BOM/delimiter detection
        $raw = stream_get_contents($fh);
        fclose($fh);

        // Strip UTF-8 BOM if present
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }

        // Normalize line endings
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);

        // Detect delimiter using the new robust method, with a fallback to comma.
        $delimiter = $this->detect_csv_delimiter($raw) ?? ',';

        // Re-open as SplFileObject for robust CSV parsing
        $tmp2 = tmpfile();
        fwrite($tmp2, $raw);
        $meta = stream_get_meta_data($tmp2);
        $pathTmp = $meta['uri'];

        $csv = new SplFileObject($pathTmp);
        $csv->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY);
        $csv->setCsvControl($delimiter);

        $map = $this->get_map();
        $settings = $this->get_settings();

        $rowIndex = 0; $added = 0; $updated = 0; $skipped = 0;
        $errors = [];
        $idx = ['url'=>null,'seo_title'=>null,'h1_title'=>null,'meta_description'=>null,'new_title'=>null];

        foreach ($csv as $row) {
            if ($row === [null] || $row === false) continue;
            $row = array_map(function($v){ return is_string($v) ? trim($v) : $v; }, $row);

            // Header detection
            if ($rowIndex === 0) {
                $lower = array_map(function($v){ return strtolower($v); }, $row);
                foreach (array_keys($idx) as $h) { $idx[$h] = array_search($h, $lower); }
                // No header? Assume url, seo_title, h1_title, meta_description
                if ($idx['url'] === false) {
                    if (count($row) >= 2 && is_string($row[0]) && preg_match('#^https?://#i', $row[0])) {
                        $idx['url']=0; $idx['seo_title']=1; $idx['h1_title']=isset($row[2])?2:null; $idx['meta_description']=isset($row[3])?3:null;
                        // first row is data -> fallthrough
                    } else {
                        $rowIndex++; continue;
                    }
                } else { $rowIndex++; continue; } // header row; next
            }

            if ($idx['url'] === null || !isset($row[$idx['url']])) { $skipped++; $rowIndex++; continue; }
            $url = esc_url_raw((string)$row[$idx['url']]);
            if (!$url) { $skipped++; $rowIndex++; continue; }

            $seoTitle = ($idx['seo_title'] !== null && $idx['seo_title'] !== false && isset($row[$idx['seo_title']])) ? $this->sanitize_text_input((string)$row[$idx['seo_title']]) : '';
            $h1Title  = ($idx['h1_title']  !== null && $idx['h1_title']  !== false && isset($row[$idx['h1_title']]))  ? $this->sanitize_text_input((string)$row[$idx['h1_title']])  : '';
            $desc     = ($idx['meta_description'] !== null && $idx['meta_description'] !== false && isset($row[$idx['meta_description']])) ? $this->sanitize_text_input((string)$row[$idx['meta_description']]) : '';
            // Backward compatibility: new_title -> seo_title if seo_title empty
            if ($seoTitle === '' && $idx['new_title'] !== null && $idx['new_title'] !== false && isset($row[$idx['new_title']])) {
                $seoTitle = $this->sanitize_text_input((string)$row[$idx['new_title']]);
            }
            if ($seoTitle === '' && $h1Title === '' && $desc === '') { $skipped++; $rowIndex++; continue; }

            $pathRel = $this->normalize_to_relative_path($url);
            if ($pathRel === null) { $skipped++; $errors[] = "External/invalid URL: $url"; $rowIndex++; continue; }

            $is_update = isset($map[$pathRel]);
            $map[$pathRel] = [
                'seo'  => $seoTitle !== '' ? $seoTitle : ($map[$pathRel]['seo']  ?? ''),
                'h1'   => $h1Title  !== '' ? $h1Title  : ($map[$pathRel]['h1']   ?? ''),
                'desc' => $desc     !== '' ? $desc     : ($map[$pathRel]['desc'] ?? ''),
            ];

            $post_id = url_to_postid($url);
            if ($post_id) {
                if ($map[$pathRel]['seo']  !== '') $this->sync_seo_title_meta($post_id, $map[$pathRel]['seo']);
                if ($map[$pathRel]['desc'] !== '') $this->sync_meta_description($post_id, $map[$pathRel]['desc']);
                if (!empty($settings['update_db']) && $map[$pathRel]['h1'] !== '') {
                    $this->update_post_title_with_backup($post_id, $map[$pathRel]['h1']);
                }
            }

            $is_update ? $updated++ : $added++;
            $rowIndex++;
        }

        $this->save_map($map);

        $msg = sprintf(__('Import completed. Added: %d, Updated: %d, Skipped: %d', 'custom-title-manager'), $added, $updated, $skipped);
        if (!empty($errors)) {
            $sample = array_slice($errors, 0, 3);
            $msg .= '<br><small>' . esc_html__('Samples:', 'custom-title-manager') . ' ' . esc_html(implode(' | ', $sample)) . '</small>';
        }
        $this->redirect_with_admin_notice('success', $msg);
    }

    private function detect_csv_delimiter($csv_string, $candidates = [',', ';', "\t"], $lines_to_check = 5) {
        $lines = array_slice(explode("\n", $csv_string), 0, $lines_to_check);
        $results = [];

        foreach ($candidates as $delimiter) {
            $line_counts = [];
            $all_lines_consistent = true;
            $first_count = null;

            foreach ($lines as $line) {
                $line = trim($line);
                if (empty($line)) {
                    continue;
                }
                $fields = str_getcsv($line, $delimiter);
                $count = count($fields);

                if ($first_count === null) {
                    $first_count = $count;
                } elseif ($count !== $first_count) {
                    $all_lines_consistent = false;
                    break;
                }
            }

            if ($all_lines_consistent && $first_count > 1) {
                $results[$delimiter] = $first_count;
            }
        }

        if (empty($results)) {
            return null;
        }

        // Return the delimiter that results in the most columns.
        arsort($results);
        return key($results);
    }

    private function redirect_with_admin_notice($type, $message) {
        set_transient('ctm_admin_notice_msg', $message, 60);
        $cls = ($type === 'success') ? 'notice-success' : 'notice-error';
        set_transient('ctm_admin_notice_cls', $cls, 60);
        wp_safe_redirect(admin_url('admin.php?page=ctm-custom-titles'));
        exit;
    }

    /* ===================== Frontend Filters ===================== */

    // Uses SEO title mapping
    public function filter_document_title($title) {
        if (is_admin() || wp_doing_ajax() || is_feed() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return $title;
        }
        $path = $this->current_request_path();
        if (!$path) return $title;
        $map = $this->get_map();
        if (isset($map[$path]['seo']) && $map[$path]['seo'] !== '') {
            return $map[$path]['seo'];
        }
        return $title;
    }

    // Uses H1 mapping
    public function filter_the_title($title, $post_id) {
        if (is_admin()) return $title;
        $permalink = get_permalink($post_id);
        if (!$permalink) return $title;
        $path = $this->normalize_to_relative_path($permalink);
        if (!$path) return $title;
        $map = $this->get_map();
        if (isset($map[$path]['h1']) && $map[$path]['h1'] !== '') {
            return $map[$path]['h1'];
        }
        return $title;
    }

    // Use meta description mapping (for SEO plugin filters)
    public function filter_meta_description($desc) {
        if (is_admin() || wp_doing_ajax() || is_feed() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return $desc;
        }
        $path = $this->current_request_path();
        if (!$path) return $desc;
        $map = $this->get_map();
        if (isset($map[$path]['desc']) && $map[$path]['desc'] !== '') {
            return $map[$path]['desc'];
        }
        return $desc;
    }

    // If no SEO plugin, add a <meta name="description"> tag
    public function inject_meta_description_if_any() {
        if (is_admin() || is_feed() || (defined('REST_REQUEST') && REST_REQUEST)) return;
        $path = $this->current_request_path();
        if (!$path) return;
        $map = $this->get_map();
        if (isset($map[$path]['desc']) && $map[$path]['desc'] !== '') {
            echo '<meta name="description" content="' . esc_attr($map[$path]['desc']) . '">' . "\n";
        }
    }

    /* ===================== Helpers & Data ===================== */

    private function get_map() {
        $raw = get_option(self::OPTION_KEY_MAP, []);
        // Migration: legacy string -> ['seo'=>..., 'h1'=>'', 'desc'=>'']
        if (is_array($raw)) {
            $changed = false;
            foreach ($raw as $k => $v) {
                if (is_string($v)) {
                    $raw[$k] = ['seo' => $v, 'h1' => '', 'desc' => ''];
                    $changed = true;
                } elseif (is_array($v)) {
                    $raw[$k] = [
                        'seo'  => isset($v['seo'])  ? (string)$v['seo']  : '',
                        'h1'   => isset($v['h1'])   ? (string)$v['h1']   : '',
                        'desc' => isset($v['desc']) ? (string)$v['desc'] : '',
                    ];
                }
            }
            if ($changed) update_option(self::OPTION_KEY_MAP, $raw, false);
            return $raw;
        }
        return [];
    }

    private function save_map($map) {
        update_option(self::OPTION_KEY_MAP, $map, false);
    }

    private function get_settings() {
        $defaults = ['update_db' => 0];
        $s = get_option(self::OPTION_KEY_SETTINGS, []);
        return wp_parse_args(is_array($s) ? $s : [], $defaults);
    }

    private function save_settings($settings) {
        update_option(self::OPTION_KEY_SETTINGS, is_array($settings) ? $settings : [], false);
    }

    private function sanitize_text_input($str) {
        $str = wp_strip_all_tags((string)$str);
        $str = htmlspecialchars_decode($str, ENT_QUOTES);
        return trim($str);
    }

    private function normalize_to_relative_path($url) {
        $site = wp_parse_url(home_url('/'));
        $u    = wp_parse_url($url);
        if (!$u || !$site) return null;
        if (isset($u['host']) && strtolower($u['host']) !== strtolower($site['host'])) return null;
        $path = isset($u['path']) ? $u['path'] : '/';
        $path = preg_replace('#//+#', '/', $path);
        $path = ($path !== '/') ? untrailingslashit($path) : '/';
        if ($path === '') $path = '/';
        if ($path[0] !== '/') $path = '/' . $path;
        return $path;
    }

    private function current_request_path() {
        $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
        $uri  = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
        $scheme = is_ssl() ? 'https://' : 'http://';
        $url = $scheme . $host . $uri;
        return $this->normalize_to_relative_path($url);
    }

    private function admin_notice_success($html_message) {
        add_action('admin_notices', function () use ($html_message) {
            echo '<div class="notice notice-success is-dismissible"><p>' . wp_kses_post($html_message) . '</p></div>';
        });
    }

    private function admin_notice_error($html_message) {
        add_action('admin_notices', function () use ($html_message) {
            echo '<div class="notice notice-error"><p>' . wp_kses_post($html_message) . '</p></div>';
        });
    }

    /* === SEO plugin metas & DB title ops === */

    private function sync_seo_title_meta($post_id, $seo_title) {
        if ($seo_title === '') return;
        if (defined('RANK_MATH_VERSION') || class_exists('\RankMath')) {
            update_post_meta($post_id, 'rank_math_title', $seo_title);
        }
        if (defined('WPSEO_VERSION') || class_exists('\WPSEO_Utils')) {
            update_post_meta($post_id, '_yoast_wpseo_title', $seo_title);
        }
    }

    private function sync_meta_description($post_id, $desc) {
        if ($desc === '') return;
        if (defined('RANK_MATH_VERSION') || class_exists('\RankMath')) {
            update_post_meta($post_id, 'rank_math_description', $desc);
        }
        if (defined('WPSEO_VERSION') || class_exists('\WPSEO_Utils')) {
            update_post_meta($post_id, '_yoast_wpseo_metadesc', $desc);
        }
    }

    private function update_post_title_with_backup($post_id, $new_title) {
        if ($new_title === '') return;
        $post = get_post($post_id);
        if (!$post) return;
        $orig = get_post_meta($post_id, self::META_ORIG_TITLE, true);
        if ($orig === '') {
            update_post_meta($post_id, self::META_ORIG_TITLE, $post->post_title);
        }
        wp_update_post([
            'ID'         => $post_id,
            'post_title' => $new_title,
        ]);
    }

    private function maybe_restore_original_title($post_id, $removed_h1) {
        $post = get_post($post_id);
        if (!$post) return;
        $orig = get_post_meta($post_id, self::META_ORIG_TITLE, true);
        if ($orig !== '') {
            if ($post->post_title === $removed_h1) {
                wp_update_post(['ID' => $post_id, 'post_title' => $orig]);
            }
            delete_post_meta($post_id, self::META_ORIG_TITLE);
        }
    }
}

new CTM_Custom_Title_Manager();
