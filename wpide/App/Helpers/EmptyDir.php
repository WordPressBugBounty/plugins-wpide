<?php
namespace WPIDE\App\Helpers;

use WPIDE\App\Services\Storage\LocalFileSystem;

class EmptyDir
{

    public static function create($path) {

        if ( ! is_dir( $path ) ) {
            wp_mkdir_p( $path );
        }

        $fs = LocalFileSystem::load($path);

        if(!$fs->fileExists('/.htaccess')){

            $fs->store('/', '.htaccess', 'Deny from all', true);
        }

        if(!$fs->fileExists('/index.html')){

            $fs->store('/', 'index.html', '', true);
        }
    }

    /**
     * A private folder inside its own parent folder. Files kept in the parent by earlier versions, or in a private
     * folder named before the site's keys changed, move into it. Safe to run again, and when nothing can be written.
     */
    public static function createPrivate($path) {

        $path = untrailingslashit($path);
        $parent = dirname($path);

        try {
            self::create($parent);
            self::create($path);
        } catch(\Exception $error) {
            // Reported when a file is saved there.
        }

        if(!is_dir($path) || !wp_is_writable($path)) {
            return;
        }

        foreach(array_diff((array) @scandir($parent), [false, '.', '..', '.htaccess', '.lock', 'index.html', basename($path)]) as $name) {

            $isPrivate = preg_match('/^[0-9a-f]{32}$/', $name) && is_dir($parent . '/' . $name);
            self::move($parent . '/' . $name, $isPrivate ? $path : $path . '/' . $name);
        }
    }

    protected static function move($from, $to) {

        // phpcs:disable WordPress.WP.AlternativeFunctions -- local files in the plugin's own folder; another request may move them at the same time.
        if(!file_exists($to)) {
            @rename($from, $to);
            return;
        }

        if(is_link($from) || !is_dir($from) || !is_dir($to)) {
            @unlink($from);
            return;
        }

        foreach(array_diff((array) @scandir($from), ['.', '..', false]) as $name) {
            self::move($from . '/' . $name, $to . '/' . $name);
        }
        @rmdir($from);
        // phpcs:enable
    }

}
