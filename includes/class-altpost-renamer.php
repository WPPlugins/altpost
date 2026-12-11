<?php
/**
 * ALTPOST_Renamer — SEO-friendly attachment filename renaming.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ALTPOST_Renamer {

    /**
     * Rename an attachment's files on disk using an AI-suggested basename (no extension).
     *
     * On success, registers 301 redirects from old original + size URLs to the new ones.
     * If a size move fails after the original was moved, rolls the original back.
     *
     * @param int    $attachment_id Attachment post ID.
     * @param string $suggested     Filename slug without extension (e.g. blue-ceramic-vase).
     * @return string|WP_Error New basename on success, or WP_Error.
     */
    public static function rename_attachment( $attachment_id, $suggested ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 || ! wp_attachment_is_image( $attachment_id ) ) {
            return new WP_Error( 'not_image', __( 'Not an image attachment.', 'altpost' ) );
        }

        $slug = self::sanitize_slug( $suggested );
        if ( '' === $slug ) {
            return new WP_Error( 'bad_filename', __( 'Could not build a valid filename.', 'altpost' ) );
        }

        $file = get_attached_file( $attachment_id );
        if ( ! $file || ! file_exists( $file ) ) {
            return new WP_Error( 'missing_file', __( 'Attachment file not found on disk.', 'altpost' ) );
        }

        $info = pathinfo( $file );
        $dir  = $info['dirname'] ?? '';
        $ext  = isset( $info['extension'] ) ? strtolower( (string) $info['extension'] ) : '';
        if ( '' === $dir || '' === $ext ) {
            return new WP_Error( 'bad_path', __( 'Could not resolve attachment path.', 'altpost' ) );
        }

        $current_slug = isset( $info['filename'] ) ? self::sanitize_slug( $info['filename'] ) : '';
        if ( $current_slug === $slug ) {
            return $info['basename'] ?? ( $slug . '.' . $ext );
        }

        $fs = self::filesystem();
        if ( is_wp_error( $fs ) ) {
            return $fs;
        }

        $old_url = (string) wp_get_attachment_url( $attachment_id );
        $old_meta = wp_get_attachment_metadata( $attachment_id );
        $old_size_urls = [];
        if ( is_array( $old_meta ) && ! empty( $old_meta['sizes'] ) && is_array( $old_meta['sizes'] ) ) {
            foreach ( array_keys( $old_meta['sizes'] ) as $size_name ) {
                $src = wp_get_attachment_image_src( $attachment_id, $size_name );
                if ( is_array( $src ) && ! empty( $src[0] ) ) {
                    $old_size_urls[ $size_name ] = (string) $src[0];
                }
            }
        }

        $new_basename = wp_unique_filename( $dir, $slug . '.' . $ext );
        $new_path     = trailingslashit( $dir ) . $new_basename;

        if ( ! $fs->move( $file, $new_path, true ) ) {
            return new WP_Error( 'rename_failed', __( 'Could not rename the original image file.', 'altpost' ) );
        }

        $meta          = is_array( $old_meta ) ? $old_meta : [];
        $moved_sizes   = []; // [ size => [ 'old' => path, 'new' => path ] ]
        $size_failed   = false;

        if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
            foreach ( $meta['sizes'] as $size => $data ) {
                if ( empty( $data['file'] ) ) {
                    continue;
                }
                $old_size_path = trailingslashit( $dir ) . $data['file'];
                if ( ! file_exists( $old_size_path ) ) {
                    continue;
                }

                $size_info = pathinfo( $data['file'] );
                $size_ext  = isset( $size_info['extension'] ) ? strtolower( (string) $size_info['extension'] ) : $ext;
                $suffix    = '';
                if ( ! empty( $size_info['filename'] ) && preg_match( '/-(\d+x\d+)$/', $size_info['filename'], $m ) ) {
                    $suffix = '-' . $m[1];
                } elseif ( ! empty( $data['width'] ) && ! empty( $data['height'] ) ) {
                    $suffix = '-' . (int) $data['width'] . 'x' . (int) $data['height'];
                }

                $new_size_base = pathinfo( $new_basename, PATHINFO_FILENAME ) . $suffix . '.' . $size_ext;
                $new_size_base = wp_unique_filename( $dir, $new_size_base );
                $new_size_path = trailingslashit( $dir ) . $new_size_base;

                if ( $fs->move( $old_size_path, $new_size_path, true ) ) {
                    $meta['sizes'][ $size ]['file'] = $new_size_base;
                    $moved_sizes[ $size ]           = [
                        'old' => $old_size_path,
                        'new' => $new_size_path,
                    ];
                } else {
                    $size_failed = true;
                    break;
                }
            }
        }

        if ( $size_failed ) {
            // Roll back size moves, then original.
            foreach ( array_reverse( $moved_sizes, true ) as $paths ) {
                if ( file_exists( $paths['new'] ) ) {
                    $fs->move( $paths['new'], $paths['old'], true );
                }
            }
            if ( file_exists( $new_path ) ) {
                $fs->move( $new_path, $file, true );
            }
            return new WP_Error( 'rename_failed', __( 'Could not rename all image sizes; no files were changed.', 'altpost' ) );
        }

        if ( is_array( $meta ) ) {
            $meta['file'] = _wp_relative_upload_path( $new_path );
            wp_update_attachment_metadata( $attachment_id, $meta );
        }

        update_attached_file( $attachment_id, $new_path );
        update_post_meta( $attachment_id, '_altpost_prev_filename', basename( $file ) );
        update_post_meta( $attachment_id, '_altpost_renamed_at', time() );

        clean_attachment_cache( $attachment_id );

        // 301 old → new so external links / Google Images keep working.
        if ( class_exists( 'ALTPOST_Redirects' ) ) {
            $new_url = (string) wp_get_attachment_url( $attachment_id );
            if ( $old_url && $new_url && $old_url !== $new_url ) {
                ALTPOST_Redirects::add( $old_url, $new_url );
            }
            foreach ( $old_size_urls as $size_name => $old_size_url ) {
                $src = wp_get_attachment_image_src( $attachment_id, $size_name );
                if ( is_array( $src ) && ! empty( $src[0] ) && $old_size_url !== $src[0] ) {
                    ALTPOST_Redirects::add( $old_size_url, (string) $src[0] );
                }
            }
        }

        return $new_basename;
    }

    /**
     * Initialize WP_Filesystem for file moves.
     *
     * @return object|WP_Error WP_Filesystem instance, or WP_Error on failure.
     */
    private static function filesystem() {
        global $wp_filesystem;

        if ( ! function_exists( 'WP_Filesystem' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        if ( is_object( $wp_filesystem ) ) {
            return $wp_filesystem;
        }

        if ( ! WP_Filesystem() || ! is_object( $wp_filesystem ) ) {
            return new WP_Error( 'fs_unavailable', __( 'Could not initialize the WordPress filesystem.', 'altpost' ) );
        }

        return $wp_filesystem;
    }

    /**
     * @param string $value Raw suggested name.
     * @return string
     */
    public static function sanitize_slug( $value ) {
        $value = strtolower( (string) $value );
        $value = pathinfo( $value, PATHINFO_FILENAME ) ?: $value;
        $value = sanitize_title( $value );
        $value = preg_replace( '/[^a-z0-9\-]+/', '-', $value );
        $value = trim( (string) $value, '-' );

        return mb_substr( $value, 0, 60 );
    }
}
