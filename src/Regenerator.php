<?php

namespace SCIO;

/**
 * Regenerates every image's sizes (the equivalent of
 * `wp media regenerate --yes`) in small AJAX batches from the settings
 * screen, so it works on hosts with no WP-CLI and never hits a
 * time limit. Files made obsolete by the regeneration (e.g. the old
 * JPEG sizes once AVIF is on) are deleted; the original upload and any
 * edited-image backups are never touched.
 */
final class Regenerator
{
    public const ACTION = 'scio_regenerate';

    public function register(): void
    {
        \add_action('wp_ajax_'.self::ACTION, [$this, 'handle']);
    }

    /**
     * Two steps, both POSTs to the same action:
     *   step=list → every image attachment ID + label, so the browser
     *               can drive the run one image per request.
     *   step=one  → regenerate the single attachment in `id`.
     *
     * One image per request keeps each call well inside host gateway
     * limits (AVIF encoding a large original is slow), and means a
     * failure only ever costs that one image.
     */
    public function handle(): void
    {
        \check_ajax_referer(self::ACTION, 'nonce');

        if (! \current_user_can('manage_options')) {
            \wp_send_json_error(['message' => 'Not allowed.'], 403);
        }

        require_once ABSPATH.'wp-admin/includes/image.php';

        if (($_POST['step'] ?? '') === 'list') {
            $this->sendList();
        }

        $this->regenerateOne((int) ($_POST['id'] ?? 0));
    }

    private function sendList(): void
    {
        $ids = \get_posts([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_mime_type' => 'image',
            'orderby' => 'ID',
            'order' => 'ASC',
            'posts_per_page' => -1,
            'fields' => 'ids',
        ]);

        $items = [];

        foreach ($ids as $id) {
            $file = \get_attached_file($id);
            $items[] = ['id' => (int) $id, 'name' => $file ? \wp_basename($file) : \get_the_title($id)];
        }

        \wp_send_json_success(['items' => $items]);
    }

    private function regenerateOne(int $id): void
    {
        if ($id <= 0 || ! \wp_attachment_is_image($id)) {
            \wp_send_json_error(['message' => 'Not an image attachment.']);
        }

        // A PHP fatal (e.g. out of memory on a huge original) would
        // otherwise end the request with an HTML error page. Turn it
        // into JSON so the browser can log it and skip to the next image.
        \register_shutdown_function(static function (): void {
            $error = \error_get_last();

            if ($error && \in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE], true)) {
                if (! \headers_sent()) {
                    \header('Content-Type: application/json; charset=utf-8');
                }

                echo \wp_json_encode(['success' => false, 'data' => ['message' => 'PHP fatal: '.$error['message']]]);
            }
        });

        try {
            $error = $this->regenerate($id);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        if ($error) {
            \wp_send_json_error(['message' => $error]);
        }

        \wp_send_json_success(['id' => $id]);
    }

    /**
     * @return string|null An error message, or null on success.
     */
    private function regenerate(int $id): ?string
    {
        if (! \wp_attachment_is_image($id)) {
            return null;
        }

        $source = \wp_get_original_image_path($id) ?: \get_attached_file($id);

        if (! $source || ! \file_exists($source)) {
            return 'original file missing';
        }

        $old = \wp_get_attachment_metadata($id) ?: [];
        $new = \wp_generate_attachment_metadata($id, $source);

        if (\is_wp_error($new)) {
            return $new->get_error_message();
        }

        if (empty($new)) {
            return 'could not generate sizes';
        }

        \wp_update_attachment_metadata($id, $new);
        $this->deleteObsolete($id, $old, $new, $source);

        return null;
    }

    private function deleteObsolete(int $id, array $old, array $new, string $original): void
    {
        $keep = \array_flip(\array_merge($this->files($new), [\wp_basename($original)]));

        foreach ((array) \get_post_meta($id, '_wp_attachment_backup_sizes', true) as $backup) {
            if (! empty($backup['file'])) {
                $keep[$backup['file']] = true;
            }
        }

        $dir = \dirname($original);

        $stale = $this->files($old);

        // Also sweep leftovers WordPress no longer tracks (e.g. JPEG sizes
        // orphaned by an earlier regenerate that didn't clean up): files
        // named <original>-<w>x<h>.<ext> or <original>-scaled.<ext>.
        $stem = \preg_quote(\pathinfo($original, PATHINFO_FILENAME), '/');

        foreach ((array) \glob($dir.'/*') as $path) {
            if (\preg_match('/^'.$stem.'-(\d+x\d+|scaled)\.(jpe?g|png|gif|webp|avif)$/i', \basename($path))) {
                $stale[] = \basename($path);
            }
        }

        foreach (\array_unique($stale) as $file) {
            if (! isset($keep[$file])) {
                \wp_delete_file($dir.'/'.$file);
            }
        }
    }

    /**
     * Every file name (not path) an attachment's metadata references.
     *
     * @return string[]
     */
    private function files(array $meta): array
    {
        $files = [];

        if (! empty($meta['file'])) {
            $files[] = \wp_basename($meta['file']);
        }

        foreach ((array) ($meta['sizes'] ?? []) as $size) {
            if (! empty($size['file'])) {
                $files[] = $size['file'];
            }
        }

        return $files;
    }
}
