<?php
/**
 * Acf Field
 *
 * The one place that turns an ACF field, or a saved field key, into the name it
 * is stored under and a key ACF's value functions accept.
 *
 * A seamless Clone lists its fields as top-level ones under a compound key
 * (`field_<clone>_field_<source>`) that `acf_get_field()` cannot look up and
 * `update_field()` would use as the meta key. Without a name prefix, the source
 * field's key (`__key`) writes the right name. With one, no key does, so the
 * field is treated as absent.
 *
 * @package BWS_Meta_Manager
 * @since Unreleased
 */

namespace BWS\MetaConductor\Core;

if (!defined('ABSPATH')) {
    exit;
}

final class AcfField {

    /**
     * A field as ACF listed it, with `write_key` added.
     *
     * @param array $field From `acf_get_fields()` or `acf_get_field()`.
     * @return array|null Null when a Clone prefixed its name.
     */
    public static function resolve(array $field): ?array {
        $name = (string) ($field['name'] ?? '');
        // ACF keeps the name from before the first Clone in `__name`.
        if ($name !== (string) ($field['__name'] ?? $name)) {
            return null;
        }
        $field['write_key'] = (string) ($field['__key'] ?? $field['key'] ?? '');

        return $field;
    }

    /**
     * The field a saved key names, plain or compound. `key` stays the saved one.
     *
     * @param string $key ACF field key.
     * @return array|null Null when ACF is absent, the key is unknown, or the
     *                    field cannot be written under its name.
     */
    public static function get(string $key): ?array {
        if ($key === '' || !function_exists('acf_get_field')) {
            return null;
        }

        $field = \acf_get_field($key);
        if (is_array($field)) {
            return self::resolve($field);
        }

        if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields')) {
            return null;
        }
        foreach ((array) \acf_get_field_groups() as $group) {
            foreach ((array) \acf_get_fields($group['key']) as $listed) {
                if (($listed['key'] ?? '') === $key) {
                    return self::resolve($listed);
                }
            }
        }

        return null;
    }
}
