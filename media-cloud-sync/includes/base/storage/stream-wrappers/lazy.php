<?php
namespace Dudlewebs\WPMCS;

defined('ABSPATH') || exit;

/**
 * Stand-in for the wpmcssw:// wrapper: paths only read as strings (e.g. core checking a file's extension)
 * never load the storage SDK; the first real read or stat swaps in the SDK wrapper and forwards to it.
 *
 * @since 1.5.3
 */
class LazyStreamWrapper {
    /** @var resource|null Set by PHP. */
    public $context;

    /** @var object|null The SDK wrapper instance this one forwards to. */
    private $inner = null;

    // An SDK wrapper sharing this one's context, or null when the SDK can't be set up.
    private function inner() {
        if ($this->inner === null) {
            $class = StreamWrapper::instance()->activate();
            if (!$class) {
                return null;
            }
            $this->inner          = new $class();
            $this->inner->context = $this->context;
        }
        return $this->inner;
    }

    public function stream_open($path, $mode, $options, &$opened_path) {
        if (!in_array($mode, ['r', 'rb'], true) || !$this->inner()) {
            return false;
        }
        return $this->inner->stream_open($path, $mode, $options, $opened_path);
    }

    public function stream_read($count) {
        return $this->inner->stream_read($count);
    }

    public function stream_eof() {
        return $this->inner->stream_eof();
    }

    public function stream_tell() {
        return $this->inner->stream_tell();
    }

    public function stream_seek($offset, $whence) {
        return $this->inner->stream_seek($offset, $whence);
    }

    public function stream_stat() {
        return $this->inner->stream_stat();
    }

    public function stream_close() {
        if ($this->inner) {
            $this->inner->stream_close();
        }
    }

    public function stream_set_option($option, $arg1, $arg2) {
        return $this->inner && method_exists($this->inner, 'stream_set_option') ? $this->inner->stream_set_option($option, $arg1, $arg2) : false;
    }

    public function stream_lock($operation) {
        return $this->inner && method_exists($this->inner, 'stream_lock') ? $this->inner->stream_lock($operation) : false;
    }

    public function stream_flush() {
        return $this->inner && method_exists($this->inner, 'stream_flush') ? $this->inner->stream_flush() : true;
    }

    public function stream_cast($cast_as) {
        return $this->inner && method_exists($this->inner, 'stream_cast') ? $this->inner->stream_cast($cast_as) : false;
    }

    public function stream_truncate($new_size) {
        return false;
    }

    public function stream_write($data) {
        return 0;
    }

    public function url_stat($path, $flags) {
        return $this->inner() ? $this->inner->url_stat($path, $flags) : false;
    }

    // Read-only, like the SDK wrappers it stands in for.
    public function unlink($path) {
        return false;
    }

    public function rename($path_from, $path_to) {
        return false;
    }

    public function mkdir($path, $mode, $options) {
        return false;
    }

    public function rmdir($path, $options) {
        return false;
    }

    public function stream_metadata($path, $option, $value) {
        return false;
    }

    public function dir_opendir($path, $options) {
        return false;
    }
}
