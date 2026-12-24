<?php

namespace WPIDE\App\Services\Storage;

use DirectoryIterator;
use Exception;
use Generator;
use League\Flysystem\FileNotFoundException;
use League\Flysystem\Util;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;
use SplFileInfo;
use WPIDE\App\Services\Service;
use League\Flysystem\Filesystem as Flysystem;

class Filesystem implements Service
{
    protected $root;
    protected $separator;
    protected $excluded_dirs;
    protected $excluded_files;
    protected $path_prefix;

    /**
     * @var Flysystem
     */
    protected $storage;

    /**
     * @var array First part of the MIME type, by file extension
     */
    protected $mime_types = [];

    public function init(array $config = [])
    {
        $this->separator = $config['separator'] ?? '/';
        $this->root = $config['root'] ?? $this->separator;
        $this->excluded_dirs = $config['excluded_dirs'] ?? [];
        $this->excluded_files = $config['excluded_files'] ?? [];

        $this->path_prefix = $this->separator;

        $adapter = $config['adapter'];

        $config = $config['config'] ?? [];

        $this->storage = new Flysystem($adapter(), $config);
    }

    public function createDir(string $path, string $name)
    {
        $destination = $this->joinPaths($this->applyPathPrefix($path), $name);

        while (! empty($this->listContents($destination, true))) {
            $destination = $this->upcountName($destination);
        }

        return $this->storage->createDir($destination);
    }

    public function createFile(string $path, string $name)
    {
        $destination = $this->joinPaths($this->applyPathPrefix($path), $name);

        while ($this->storage->has($destination)) {
            $destination = $this->upcountName($destination);
        }

        $this->storage->put($destination, '');
    }

    public function fileExists(string $path)
    {
        $path = $this->applyPathPrefix($path);

        return $this->storage->has($path);
    }

    public function isDir(string $path): bool
    {
        $path = $this->applyPathPrefix($path);

        try {
            return $this->storage->getSize($path) === false;
        }catch (\Exception $error) {
            return false;
        }
    }

    public function copyFile(string $source, string $destination)
    {
        $source = $this->applyPathPrefix($source);
        $destination = $this->joinPaths($this->applyPathPrefix($destination), $this->getBaseName($source));

        while ($this->storage->has($destination)) {
            $destination = $this->upcountName($destination);
        }

        return $this->storage->copy($source, $destination);
    }

    public function copyDir(string $source, string $destination)
    {
        $source = $this->applyPathPrefix($this->addSeparators($source));
        $destination = $this->applyPathPrefix($this->addSeparators($destination));
        $source_dir = $this->getBaseName($source);
        $real_destination = $this->joinPaths($destination, $source_dir);

        while (! empty($this->listContents($real_destination, true))) {
            $real_destination = $this->upcountName($real_destination);
        }

        $contents = $this->listContents($source, true);

        if (empty($contents)) {
            $this->storage->createDir($real_destination);
        }

        foreach ($contents as $file) {
            $source_path = $this->separator.ltrim($file['path'], $this->separator);
            $path = substr($source_path, strlen($source), strlen($source_path));

            if ($file['type'] == 'dir') {

                $this->storage->createDir($this->joinPaths($real_destination, $path));

                continue;
            }

            if ($file['type'] == 'file') {
                $this->storage->copy($file['path'], $this->joinPaths($real_destination, $path));
            }
        }
    }

    public function deleteDir(string $path)
    {
        return $this->storage->deleteDir($this->applyPathPrefix($path));
    }

    public function deleteFile(string $path)
    {
        return $this->storage->delete($this->applyPathPrefix($path));
    }

    public function readStream(string $path): array
    {
        if ($this->isDir($path)) {
            throw new Exception('Cannot stream directory');
        }

        $path = $this->applyPathPrefix($path);

        return [
            'filename' => $this->getBaseName($path),
            'stream' => $this->storage->readStream($path),
            'filesize' => $this->storage->getSize($path),
        ];
    }

    public function read(string $path): array
    {
        if ($this->isDir($path)) {
            throw new Exception('Cannot read directory');
        }

        $path = $this->applyPathPrefix($path);

        return [
            'filename' => $this->getBaseName($path),
            'contents' => $this->storage->read($path),
            'filesize' => $this->storage->getSize($path),
        ];
    }

    public function move(string $from, string $to): bool
    {
        $from = $this->applyPathPrefix($from);
        $to = $this->applyPathPrefix($to);

        while ($this->storage->has($to)) {
            $to = $this->upcountName($to);
        }

        return $this->storage->rename($from, $to);
    }

    public function rename(string $destination, string $from, string $to): bool
    {
        $from = $this->joinPaths($this->applyPathPrefix($destination), $from);
        $to = $this->joinPaths($this->applyPathPrefix($destination), $to);

        while ($this->storage->has($to)) {
            $to = $this->upcountName($to);
        }

        return $this->storage->rename($from, $to);
    }

    public function store(string $path, string $name, $content, bool $overwrite = false): bool
    {
        $destination = $this->joinPaths($this->applyPathPrefix($path), $name);

        while ($this->storage->has($destination)) {
            if ($overwrite) {
                $this->storage->delete($destination);
            } else {
                $destination = $this->upcountName($destination);
            }
        }

        return $this->storage->put($destination, $content);
    }

    /**
     * @throws FileNotFoundException
     */
    public function storeStream(string $path, string $name, $resource, bool $overwrite = false): bool
    {
        $destination = $this->joinPaths($this->applyPathPrefix($path), $name);

        while ($this->storage->has($destination)) {
            if ($overwrite) {
                $this->storage->delete($destination);
            } else {
                $destination = $this->upcountName($destination);
            }
        }

        return $this->storage->putStream($destination, $resource);
    }

    /**
     * @throws FileNotFoundException
     */
    public function storeStreamFromContent(string $path, string $name, $content, bool $overwrite = false): bool
    {
        $stream = tmpfile();
        fwrite($stream, $content); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- WP_Filesystem has no stream API; streams keep large files out of memory.
        rewind($stream);

        $res = $this->storeStream($path, $name, $stream, $overwrite);

        if (is_resource($stream)) {
            fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        }

        return $res;
    }

    public function setPathPrefix(string $path_prefix)
    {
        $this->path_prefix = $this->addSeparators($path_prefix);
    }

    public function getSeparator()
    {
        return $this->separator;
    }

    public function getPathPrefix(): string
    {
        return $this->path_prefix;
    }

    public function listContents($path, $recursive = false, $filter = null): array
    {

        $results = $this->storage->listContents($path, $recursive);

        if(!empty($this->excluded_dirs) || !empty($this->excluded_files)) {

            $results = array_filter($results, function ($item) {

                $item_path = realpath($this->root . $this->stripPathPrefix($item['path']));

                if ($item['type'] === 'dir' && !empty($this->excluded_dirs)) {

                    $item_path .= $this->separator;

                    return !$this->isPathExcluded($item_path, $this->excluded_dirs);

                }else if ($item['type'] === 'file' && !empty($this->excluded_files)) {

                    return !$this->isPathExcluded($item_path, $this->excluded_files);
                }

            });
        }

        if(!empty($filter)) {
            if($filter === 'image') {
                $results = array_filter($results, function ($item) {
                    if($item['type'] === 'file' && !in_array($item['extension'], ['jpg', 'jpeg', 'gif', 'png'])) {
                        return false;
                    }
                    return true;
                });
            }
        }

        return $results;
    }

    /**
     * @throws Exception
     */
    public function getDirectoryCollection(string $path, bool $recursive = false, $filter = null): DirectoryCollection
    {
        $collection = new DirectoryCollection($path);

        if (! $recursive) {
            foreach ($this->getEntries($path, $filter) as $entry) {
                $collection->add($entry);
            }

            return $collection;
        }

        foreach ($this->listContents($this->applyPathPrefix($path), $recursive, $filter) as $entry) {

            // By default, only 'path' and 'type' is present

            $is_dir =  $entry['type'] === 'dir';
            $name = $this->getBaseName($entry['path']);
            $user_path = $this->stripPathPrefix($entry['path']);
            $size = isset($entry['size']) ? $entry['size'] : 0;
            $timestamp = isset($entry['timestamp']) ? $entry['timestamp'] : 0;

            $mime = $this->getMimetype($entry['path']);
            $dir_info = $is_dir ? $this->dirInfo($entry['path'], $filter) : [];

            $collection->addFile($entry['type'], $dir_info, $user_path, $path, $mime, $name, $size, $timestamp);
        }

        return $collection;
    }

    /**
     * The JSON of getDirectoryCollection($path, false, $filter), made entry by entry: a folder can hold tens of
     * thousands of files, and all of them as arrays need more memory than many servers allow.
     *
     * @throws Exception
     */
    public function getDirectoryJson(string $path, $filter = null): string
    {
        $names = [];
        $entries = [];

        foreach ($this->getEntries($path, $filter) as $entry) {
            $json = json_encode($entry);

            if ($json === false) {
                // A name that is not valid UTF-8 must not hide the rest of the folder.
                continue;
            }

            $names[$entry['type']][] = $entry['name'];
            $entries[$entry['type']][] = $json;
        }

        // Same order as DirectoryCollection: by type, then by name.
        ksort($names);
        $files = '';

        foreach (array_keys($names) as $type) {
            asort($names[$type]);

            foreach (array_keys($names[$type]) as $i) {
                $files .= ($files === '' ? '' : ',') . $entries[$type][$i];
                unset($entries[$type][$i]);
            }
        }

        return '{"location":' . json_encode($path) . ',"files":[' . $files . ']}';
    }

    /**
     * What a folder contains, as shown by the file manager.
     */
    protected function getEntries(string $path, $filter = null): Generator
    {
        $prefixed = $this->applyPathPrefix($path);
        $directory = $this->addSeparators(Util::normalizePath($prefixed));

        foreach ($this->scan($prefixed) as $name => $file) {
            $is_dir = $file->isDir();
            $extension = pathinfo($name, PATHINFO_EXTENSION);

            if (! $is_dir && $this->isFilteredOut($extension, $filter)) {
                continue;
            }

            try {
                $size = $is_dir ? 0 : $file->getSize();
                $timestamp = $file->getMTime();
            } catch (\RuntimeException $error) {
                // Deleted since the folder was opened.
                continue;
            }

            yield DirectoryCollection::createEntry(
                $is_dir ? 'dir' : 'file',
                $is_dir ? $this->dirInfo($directory . $name, $filter) : [],
                $this->stripPathPrefix($directory . $name),
                $path,
                $this->getMimeTypeOfExtension($extension),
                $name,
                $size,
                $timestamp
            );
        }

        if (empty($filter) && $this->addSeparators($path) !== $this->separator) {
            yield DirectoryCollection::createEntry('back', [], $this->getParent($path), $path, '', '..', 0, 0);
        }
    }

    /**
     * Files and folders directly in a folder, by name, without links and excluded paths.
     *
     * @return Generator<string, SplFileInfo>
     */
    protected function scan(string $path): Generator
    {
        $path = Util::normalizePath($path);
        $location = $this->storage->getAdapter()->applyPathPrefix($path);
        $real_location = realpath($location);

        if ($real_location === false || ! is_dir($real_location)) {
            return;
        }

        $real_location = rtrim($real_location, '/\\') . $this->separator;

        foreach (new DirectoryIterator($location) as $file) {
            if ($file->isDot() || $file->isLink()) {
                continue;
            }

            $name = $file->getFilename();

            if ($file->isDir()) {
                $excluded = $this->isPathExcluded($real_location . $name . $this->separator, $this->excluded_dirs);
            } elseif ($file->isFile()) {
                $excluded = $this->isPathExcluded($real_location . $name, $this->excluded_files);
            } else {
                continue;
            }

            if (! $excluded) {
                yield $name => $file;
            }
        }
    }

    protected function isFilteredOut(string $extension, $filter): bool
    {
        return $filter === 'image' && ! in_array($extension, ['jpg', 'jpeg', 'gif', 'png']);
    }

    protected function getMimeTypeOfExtension(string $extension): string
    {
        $extension = strtolower($extension);

        if (! isset($this->mime_types[$extension])) {
            $mime = (new ExtensionMimeTypeDetector())->detectMimeTypeFromPath('file.' . $extension);
            $this->mime_types[$extension] = explode('/', (string) $mime)[0];
        }

        return $this->mime_types[$extension];
    }

    protected function isPathExcluded($path, $excluded): bool
    {
        $path = wp_normalize_path($path);
        
        foreach ($excluded as $exclude) {

            $force_include = str_contains($exclude, "!");
            $exclude = str_replace("!", "", $exclude);

            $matches = str_contains($path, $exclude);

            if(!$matches && str_contains($exclude, '*')) {
                $pattern = '/'.str_replace("\*", "[^\/]+", preg_quote($exclude, '/')).'/';
                $matches = preg_match($pattern, $path) === 1;
            }

            if($matches) {

                if($force_include) {
                    return false;
                }

                return true;
            }
        }

        return false;
    }

    protected function dirInfo(string $path, $filter = null): array
    {
        $has_dirs = false;
        $has_files = false;

        try {
            foreach ($this->scan($path) as $name => $file) {

                if ($file->isDir()) {
                    $has_dirs = true;
                } elseif (! $this->isFilteredOut(pathinfo($name, PATHINFO_EXTENSION), $filter)) {
                    $has_files = true;
                }

                // Only what is in the folder matters, not how much: do not read the rest of it.
                if ($has_dirs && $has_files) {
                    break;
                }
            }
        } catch (\UnexpectedValueException | \LogicException $error) {
            // A folder that cannot be read must not hide the folder it is in.
        }

        return [
            'is_empty' => ! $has_dirs && ! $has_files,
            'has_dirs' => $has_dirs,
            'has_files' => $has_files
        ];
    }

    /**
     * @throws Exception
     */
    public function getDirSize($path): int
    {
        $size = 0;
        $path = $this->addSeparators($this->applyPathPrefix($path));

        foreach ($this->scan($path) as $name => $file) {
            $size += $file->isDir() ? $this->getDirSize($this->stripPathPrefix($path . $name)) : $file->getSize();
        }

        return $size;
    }

    protected function upcountCallback($matches): string
    {
        $index = isset($matches[1]) ? intval($matches[1]) + 1 : 1;
        $ext = isset($matches[2]) ? $matches[2] : '';

        return ' ('.$index.')'.$ext;
    }

    public function upcountName($name)
    {
        return preg_replace_callback(
            '/(?:(?: \(([\d]+)\))?(\.[^.]+))?$/',
            [$this, 'upcountCallback'],
            $name,
            1
        );
    }

    private function applyPathPrefix(string $path): string
    {
        if ($path == '..'
            || strpos($path, '..'.$this->separator) !== false
            || strpos($path, $this->separator.'..') !== false
        ) {
            $path = $this->separator;
        }
        return $this->joinPaths($this->getPathPrefix(), $path);
    }

    private function stripPathPrefix(string $path): string
    {
        $path = $this->separator.ltrim($path, $this->separator);

        if (substr($path, 0, strlen($this->getPathPrefix())) == $this->getPathPrefix()) {
            $path = $this->separator.substr($path, strlen($this->getPathPrefix()));
        }

        return $path;
    }

    private function addSeparators(string $dir): string
    {
        if (! $dir || $dir == $this->separator || ! trim($dir, $this->separator)) {
            return $this->separator;
        }

        return $this->separator.trim($dir, $this->separator).$this->separator;
    }

    private function joinPaths(string $path1, string $path2): string
    {
        if (! $path2 || ! trim($path2, $this->separator)) {
            return $this->addSeparators($path1);
        }

        return $this->addSeparators($path1).ltrim($path2, $this->separator);
    }

    private function getParent(string $dir): string
    {
        if (! $dir || $dir == $this->separator || ! trim($dir, $this->separator)) {
            return $this->separator;
        }

        $tmp = explode($this->separator, trim($dir, $this->separator));
        array_pop($tmp);

        return $this->separator.trim(implode($this->separator, $tmp), $this->separator);
    }

    private function getBaseName(string $path): string
    {
        if (! $path || $path == $this->separator || ! trim($path, $this->separator)) {
            return $this->separator;
        }

        $tmp = explode($this->separator, trim($path, $this->separator));

        return  (string) array_pop($tmp);
    }

    private function getMimetype(string $path): string
    {
        if (! $path || $path == $this->separator || ! trim($path, $this->separator)) {
            return $this->separator;
        }

        $mime = $this->storage->getMimetype($path);
        return !empty($mime) && is_string($mime) ? explode('/', $mime)[0] : false;
    }
}
