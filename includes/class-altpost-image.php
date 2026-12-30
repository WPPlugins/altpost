<?php

/**

 * ALTPOST_Image — Shared image byte fetching for vision providers.

 */



if ( ! defined( 'ABSPATH' ) ) {

    exit;

}



class ALTPOST_Image {



    /**

     * Fetch image bytes from local disk or HTTP.

     *

     * @param string $image_url

     * @param int    $timeout

     * @return array{b64:string,mime:string}|WP_Error

     */

    public static function fetch_data( $image_url, $timeout = 30 ) {

        $local = self::read_local_upload( $image_url );

        if ( is_array( $local ) ) {

            return $local;

        }



        $resp = wp_remote_get( $image_url, [ 'timeout' => max( 5, (int) $timeout ) ] );

        if ( is_wp_error( $resp ) ) {

            return new WP_Error( 'fetch_failed', $resp->get_error_message() );

        }



        $code = wp_remote_retrieve_response_code( $resp );

        if ( $code < 200 || $code >= 300 ) {

            return new WP_Error( 'fetch_failed', 'Could not fetch image: HTTP ' . $code );

        }



        $bytes = wp_remote_retrieve_body( $resp );

        $mime  = wp_remote_retrieve_header( $resp, 'content-type' );



        return self::prepare_image_data( $bytes, $mime ?: 'image/jpeg', $image_url );

    }



    /**

     * Build a data: URL suitable for OpenAI vision requests.

     */

    public static function data_url( array $image_data ) {

        return 'data:' . $image_data['mime'] . ';base64,' . $image_data['b64'];

    }



    /**

     * Read from uploads directory when the URL maps to a local file.

     *

     * @return array{b64:string,mime:string}|null

     */

    private static function read_local_upload( $image_url ) {

        $upload_dir = wp_upload_dir();

        if ( empty( $upload_dir['baseurl'] ) || empty( $upload_dir['basedir'] ) ) {

            return null;

        }



        if ( 0 !== strpos( (string) $image_url, $upload_dir['baseurl'] ) ) {

            return null;

        }



        $relative   = substr( $image_url, strlen( $upload_dir['baseurl'] ) );

        $local_path = $upload_dir['basedir'] . $relative;



        if ( ! file_exists( $local_path ) || ! is_readable( $local_path ) ) {

            return null;

        }



        $bytes = file_get_contents( $local_path );

        if ( false === $bytes ) {

            return null;

        }



        $mime = function_exists( 'mime_content_type' )

            ? mime_content_type( $local_path )

            : wp_check_filetype( $local_path )['type'];



        $prepared = self::prepare_image_data( $bytes, $mime ?: 'image/jpeg', $image_url );

        return is_wp_error( $prepared ) ? null : $prepared;

    }



    /**

     * @return array{b64:string,mime:string}|WP_Error

     */

    private static function prepare_image_data( $bytes, $mime, $image_url ) {

        $mime = self::normalize_mime( $mime );



        if ( self::is_svg( $mime, $image_url, $bytes ) ) {

            $png = self::rasterize_svg( $bytes );

            if ( is_wp_error( $png ) ) {

                return $png;

            }

            $bytes = $png;

            $mime  = 'image/png';

        }

        if ( self::is_avif( $mime, $image_url ) ) {

            $converted = self::rasterize_avif( $bytes );

            if ( is_array( $converted ) && ! empty( $converted['bytes'] ) && ! empty( $converted['mime'] ) ) {

                $bytes = $converted['bytes'];

                $mime  = $converted['mime'];

            }

        }



        return [

            'b64'  => base64_encode( $bytes ),

            'mime' => $mime,

        ];

    }



    private static function is_avif( $mime, $image_url ) {

        if ( false !== strpos( strtolower( (string) $mime ), 'avif' ) ) {

            return true;

        }

        $path = wp_parse_url( $image_url, PHP_URL_PATH );

        return is_string( $path ) && (bool) preg_match( '/\.avif([?#]|$)/i', $path );

    }



    /**
     * Convert AVIF bytes to JPEG/PNG when the local image library can decode them.
     * Vision providers often reject AVIF; WordPress still stores those attachments.
     *
     * @param string $bytes Raw AVIF bytes.
     * @return array{bytes:string,mime:string}|null
     */
    private static function rasterize_avif( $bytes ) {

        if ( ! is_string( $bytes ) || '' === $bytes ) {

            return null;

        }

        if ( function_exists( 'imagecreatefromstring' ) ) {

            $im = @imagecreatefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

            if ( $im ) {

                ob_start();

                imagejpeg( $im, null, 86 );

                $jpeg = (string) ob_get_clean();

                imagedestroy( $im );

                if ( '' !== $jpeg ) {

                    return [ 'bytes' => $jpeg, 'mime' => 'image/jpeg' ];

                }

            }

        }

        if ( extension_loaded( 'imagick' ) && class_exists( 'Imagick' ) ) {

            try {

                $im = new Imagick();

                $im->readImageBlob( $bytes );

                $im->setImageFormat( 'jpeg' );

                $jpeg = $im->getImageBlob();

                $im->clear();

                if ( is_string( $jpeg ) && '' !== $jpeg ) {

                    return [ 'bytes' => $jpeg, 'mime' => 'image/jpeg' ];

                }

            } catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch

                return null;

            }

        }

        return null;

    }



    private static function is_svg( $mime, $image_url, $bytes ) {

        if ( false !== strpos( strtolower( (string) $mime ), 'svg' ) ) {

            return true;

        }



        $path = wp_parse_url( $image_url, PHP_URL_PATH );

        if ( is_string( $path ) && preg_match( '/\.svgz?([?#]|$)/i', $path ) ) {

            return true;

        }



        $start = ltrim( substr( (string) $bytes, 0, 256 ) );



        return 0 === strpos( $start, '<svg' )

            || ( 0 === strpos( $start, '<?xml' ) && false !== strpos( $start, '<svg' ) );

    }



    /**

     * @return string|WP_Error PNG bytes.

     */

    private static function rasterize_svg( $svg_bytes ) {

        if ( extension_loaded( 'imagick' ) && class_exists( 'Imagick' ) ) {

            try {

                $im = new Imagick();

                $im->setBackgroundColor( new ImagickPixel( 'white' ) );

                $im->setResolution( 192, 192 );

                $im->readImageBlob( $svg_bytes );

                $im->setImageFormat( 'png' );

                if ( defined( 'Imagick::LAYERMETHOD_FLATTEN' ) ) {

                    $im = $im->mergeImageLayers( Imagick::LAYERMETHOD_FLATTEN );

                }

                $png = $im->getImageBlob();

                $im->clear();



                return $png;

            } catch ( Exception $e ) {

                return new WP_Error( 'svg_rasterize_failed', $e->getMessage() );

            }

        }



        $png = self::rasterize_svg_cli( $svg_bytes );

        if ( is_string( $png ) ) {

            return $png;

        }



        return new WP_Error(

            'svg_rasterize_failed',

            __( 'SVG images require the PHP imagick extension (ImageMagick with SVG support).', 'altpost' )

        );

    }



    /**

     * @return string|null PNG bytes.

     */

    private static function rasterize_svg_cli( $svg_bytes ) {

        $tmp = tempnam( sys_get_temp_dir(), 'altpost_svg_' );

        if ( false === $tmp ) {

            return null;

        }



        $svg_path = $tmp . '.svg';

        $png_path = $tmp . '.png';

        file_put_contents( $svg_path, $svg_bytes );



        $cmds = [

            [ 'magick', $svg_path, $png_path ],

            [ 'convert', $svg_path, $png_path ],

            [ 'rsvg-convert', '-o', $png_path, $svg_path ],

        ];



        foreach ( $cmds as $parts ) {

            if ( ! self::command_exists( $parts[0] ) ) {

                continue;

            }



            $cmd = escapeshellarg( $parts[0] );

            for ( $i = 1, $n = count( $parts ); $i < $n; $i++ ) {

                $cmd .= ' ' . escapeshellarg( $parts[ $i ] );

            }



            @exec( $cmd . ' 2>&1', $output, $code );

            if ( 0 === $code && is_readable( $png_path ) && filesize( $png_path ) > 0 ) {

                $png = file_get_contents( $png_path );

                wp_delete_file( $svg_path );
                wp_delete_file( $png_path );
                wp_delete_file( $tmp );

                return false !== $png ? $png : null;
            }
        }

        wp_delete_file( $svg_path );
        wp_delete_file( $png_path );
        wp_delete_file( $tmp );



        return null;

    }



    private static function command_exists( $command ) {

        if ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) ) {

            $probe = @shell_exec( 'where ' . escapeshellarg( $command ) . ' 2>nul' );

        } else {

            $probe = @shell_exec( 'command -v ' . escapeshellarg( $command ) . ' 2>/dev/null' );

        }



        return is_string( $probe ) && '' !== trim( $probe );

    }



    private static function normalize_mime( $mime ) {

        $mime = strtolower( trim( (string) $mime ) );

        if ( false !== strpos( $mime, ';' ) ) {

            $mime = trim( strtok( $mime, ';' ) );

        }

        return $mime ?: 'image/jpeg';

    }

}


