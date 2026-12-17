<?php
/**
 * The icon library
 *
 * @package   SVGBlock
 * @author    Phi Phan <mrphipv@gmail.com>
 * @copyright Copyright (c) 2022, Phi Phan
 */

namespace SVGBlock;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

if ( is_readable( SVG_BLOCK_PATH . '/vendor/autoload.php' ) ) {
	require SVG_BLOCK_PATH . '/vendor/autoload.php';
}

// The sanitizer of the SVG is a runtime dependency, it is loaded with the
// autoloader of Composer. The plugin does not fatal when it is missing,
// the features that need it are disabled.
if ( class_exists( \enshrined\svgSanitize\Sanitizer::class ) ) {
	/**
	 * SVG allowed tags
	 */
	class SVGBlockAllowedTags extends \enshrined\svgSanitize\data\AllowedTags {
		/**
		 * Returns an array of tags
		 *
		 * @return array
		 */
		public static function getTags() {
			$defaults = parent::getTags();

			/**
			 * Legacy filter of the allowed tags.
			 *
			 * @var array
			 */
			$tags = apply_filters( 'svg_allowed_tags', $defaults );

			if ( ! \is_array( $tags ) ) {
				$tags = $defaults;
			}

			/**
			 * Filters the tags that are allowed in an SVG.
			 *
			 * @param array $tags The allowed tags.
			 */
			$tags = apply_filters( 'boldblocks_svg_block_allowed_tags', $tags );

			return \is_array( $tags ) ? $tags : $defaults;
		}
	}

	/**
	 * SVG allowed attributes
	 */
	class SVGBlockAllowedAttributes extends \enshrined\svgSanitize\data\AllowedAttributes {
		/**
		 * Returns an array of attributes
		 *
		 * @return array
		 */
		public static function getAttributes() {
			$defaults = parent::getAttributes();

			/**
			 * Legacy filter of the allowed attributes.
			 *
			 * @var array
			 */
			$attributes = apply_filters( 'svg_allowed_attributes', $defaults );

			if ( ! \is_array( $attributes ) ) {
				$attributes = $defaults;
			}

			/**
			 * Filters the attributes that are allowed in an SVG.
			 *
			 * @param array $attributes The allowed attributes.
			 */
			$attributes = apply_filters( 'boldblocks_svg_block_allowed_attributes', $attributes );

			return \is_array( $attributes ) ? $attributes : $defaults;
		}
	}
}

if ( ! class_exists( IconLibrary::class ) ) :
	/**
	 * The controller class for icon library.
	 */
	class IconLibrary {
		/**
		 * The transient key of the sanitized SVG images of the media library.
		 *
		 * @var string
		 */
		private const MEDIA_SVGS_CACHE_KEY = 'svg_block_media_svgs';

		/**
		 * The version of the payload of the media library cache.
		 *
		 * @var int
		 */
		private const MEDIA_SVGS_CACHE_VERSION = 1;

		/**
		 * The lifetime of the media library cache in seconds.
		 *
		 * The cache is dropped by the attachment hooks. The lifetime is a
		 * backstop for the changes that bypass the hooks, not the invalidation.
		 * The constant is resolved when the transient is written, this file is
		 * loaded before WordPress defines HOUR_IN_SECONDS.
		 *
		 * @var int
		 */
		private const MEDIA_SVGS_CACHE_TTL_HOURS = 4;

		/**
		 * Plugin instance
		 *
		 * @var IconLibrary
		 */
		private static $instance;

		/**
		 * The sanitizer
		 *
		 * @var \enshrined\svgSanitize\Sanitizer|null
		 */
		private $sanitizer;

		/**
		 * A dummy constructor
		 */
		private function __construct() {
			// The sanitizer of the SVG is a runtime dependency, it is
			// missing when the package of the plugin does not hold the
			// vendor directory.
			$this->sanitizer = class_exists( \enshrined\svgSanitize\Sanitizer::class ) ? new \enshrined\svgSanitize\Sanitizer() : null;
		}

		/**
		 * Does the plugin have the sanitizer of the SVG?
		 *
		 * @return bool
		 */
		public function has_sanitizer() {
			return null !== $this->sanitizer;
		}

		/**
		 * Initialize the instance.
		 *
		 * @return IconLibrary
		 */
		public static function get_instance() {
			if ( ! isset( self::$instance ) ) {
				self::$instance = new IconLibrary();
			}

			return self::$instance;
		}

		/**
		 * Run main hooks
		 *
		 * @return void
		 */
		public function run() {
			// Add rest api endpoint to query icon library.
			add_action( 'rest_api_init', [ $this, 'register_icon_library_endpoint' ] );

			// The sanitized media library is cached in one transient, drop it
			// when an attachment changes so new and edited files show up.
			add_action( 'add_attachment', [ $this, 'flush_media_svgs_cache' ] );
			add_action( 'edit_attachment', [ $this, 'flush_media_svgs_cache' ] );
			add_action( 'delete_attachment', [ $this, 'flush_media_svgs_cache' ] );

			// `wp_update_attachment_metadata` is a filter, not an action: the
			// callback has to return the metadata for the callbacks that
			// follow it. A callback that returns nothing sets the metadata to
			// null and breaks the strict callbacks of other plugins.
			add_filter( 'wp_update_attachment_metadata', [ $this, 'flush_media_svgs_cache' ], 10, 1 );

			// The sanitizer of the SVG is missing, the upload of the SVG
			// images is disabled, the administrator is notified.
			if ( ! $this->has_sanitizer() ) {
				add_action( 'admin_notices', [ $this, 'display_missing_sanitizer_notice' ] );

				return;
			}

			// The documented filter is the canonical switch, the legacy
			// filter is applied first so existing sites keep working.
			$allow_upload = apply_filters( 'boldblocks_svg_block_allow_upload_svg_image', true );
			$allow_upload = apply_filters( 'boldblocks_svg_block_allow_upload_svg', $allow_upload );

			// Allow uploading svg images to the media library.
			if ( $allow_upload ) {
				// Allow SVG upload.
				add_filter( 'upload_mimes', [ $this, 'mime_types_support_svg' ] );

				// Handle upload via REST API.
				add_filter( 'wp_handle_sideload_prefilter', [ $this, 'handle_svg_upload' ] );

				// Handle SVG upload.
				add_filter( 'wp_handle_upload_prefilter', [ $this, 'handle_svg_upload' ] );

				// Display svg images.
				add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_svg_thumb_style' ] );

				// Add metadata to svg images.
				add_filter( 'wp_update_attachment_metadata', [ $this, 'update_svg_metadata' ], 10, 2 );
			}
		}

		/**
		 * Display the notice of the missing sanitizer of the SVG.
		 *
		 * @return void
		 */
		public function display_missing_sanitizer_notice() {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}

			echo '<div class="notice notice-error"><p>' .
				esc_html(
					__(
						'The SVG Block plugin needs the enshrined/svg-sanitize library to upload SVG images. The library is missing, the upload of the SVG images is disabled.',
						'svg-block'
					)
				) .
				'</p></div>';
		}


		/**
		 * Build a custom endpoint to query icon library.
		 *
		 * @return void
		 */
		public function register_icon_library_endpoint() {
			register_rest_route(
				'svgblock/v1',
				'/getIconLibrary/',
				array(
					'methods'             => 'GET',
					'callback'            => [ $this, 'get_icon_library' ],
					'permission_callback' => function () {
						return current_user_can( 'edit_posts' );
					},
				)
			);
		}

		/**
		 * Get icon library.
		 *
		 * The callback of the endpoint returns the response, the server
		 * of the REST API sends it. The function `wp_send_json()` ends the
		 * request, the filters of the response are not applied when the
		 * endpoint sends the JSON itself.
		 *
		 * The bundled library is always reported as a successful response.
		 * The response does not distinguish a disabled or a missing bundled
		 * library from an empty one, the media library icons are returned
		 * either way.
		 *
		 * @param WP_REST_Request $request The request object.
		 * @return WP_REST_Response The response of the endpoint.
		 */
		public function get_icon_library( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Part of the REST API callback signature.
			$icons = $this->query_svg_images();

			if ( apply_filters( 'boldblocks_svg_block_load_icons_from_library', true ) ) {
				$icons = array_merge( $icons, $this->get_bundled_icons() );
			}

			return new \WP_REST_Response(
				[
					'data'    => $icons,
					'success' => true,
				]
			);
		}

		/**
		 * Get the bundled icon library.
		 *
		 * The library is decoded once per request and kept in the object
		 * cache, the key holds the modification time of the file.
		 *
		 * @return array
		 */
		private function get_bundled_icons() {
			$icons_file = SVG_BLOCK_PATH . 'data/icon-library/icons.json';

			if ( ! \file_exists( $icons_file ) ) {
				return [];
			}

			$cache_key = 'bundled_icons_' . (int) \filemtime( $icons_file );
			$icons     = wp_cache_get( $cache_key, 'boldblocks_svg_block' );

			if ( \is_array( $icons ) ) {
				return $icons;
			}

			$icons = wp_json_file_decode( $icons_file, [ 'associative' => true ] );

			// Only merge a valid icon list.
			if ( ! \is_array( $icons ) ) {
				return [];
			}

			wp_cache_set( $cache_key, $icons, 'boldblocks_svg_block' );

			return $icons;
		}

		/**
		 * Query SVG images from the library
		 *
		 * The sanitized media library is cached in one transient. The cache is
		 * shared by the users, so the cached entries are filtered with the
		 * read permission of the current user on every request.
		 *
		 * Only the attachments whose content is publicly viewable are served:
		 * the SVG of a private post is not part of the icon library, not even
		 * for the users that are allowed to read the post.
		 *
		 * @return array
		 */
		private function query_svg_images() {
			$media_svgs = [];

			// Without the sanitizer the media SVGs can never be returned.
			if ( ! $this->has_sanitizer() ) {
				return $media_svgs;
			}

			$post_status   = $this->get_media_post_status();
			$limit         = (int) apply_filters( 'boldblocks_svg_block_limit_svgs', 500 );
			$max_file_size = (int) apply_filters( 'boldblocks_svg_block_max_svg_file_size', MB_IN_BYTES );

			// The sites that do not want a transient read the files every time.
			if ( ! $this->is_media_cache_enabled() ) {
				$media_svgs = $this->build_media_svgs( $post_status, $limit, $max_file_size );

				return $this->filter_media_svgs( $media_svgs );
			}

			// The cached library is only valid for the query arguments and
			// the sanitizer that produced it.
			$cache_args = [
				'version'       => self::MEDIA_SVGS_CACHE_VERSION,
				'sanitizer'     => $this->get_sanitizer_signature(),
				'post_status'   => $post_status,
				'limit'         => $limit,
				'max_file_size' => $max_file_size,
			];

			// A cached library that is empty is dropped instead of being reused,
			// so a SVG added without the attachment hooks appears on the next
			// request.
			$cached = $this->read_cached_media_svgs(
				get_transient( self::MEDIA_SVGS_CACHE_KEY ),
				$cache_args
			);

			// A cache that is stale or empty is dropped, the library is read
			// again. A stale cache holds the markup of an older sanitizer or
			// the icons of the attachments that no longer exist.
			if ( null === $cached || [] === $cached ) {
				$this->flush_media_svgs_cache();
			}

			if ( \is_array( $cached ) && [] !== $cached ) {
				return $this->filter_media_svgs( $cached );
			}

			$media_svgs = $this->build_media_svgs( $post_status, $limit, $max_file_size );

			// The transient is written for the sites that have a library to read,
			// not for the sites without SVG in the media library.
			if ( [] !== $media_svgs ) {
				$this->cache_media_svgs( $media_svgs, $cache_args );
			}

			return $this->filter_media_svgs( $media_svgs );
		}

		/**
		 * Get the post statuses of the attachments that are queried.
		 *
		 * The statuses are fixed to the ones that hold the attachments of the
		 * published posts. The filter can narrow the query, it cannot widen
		 * it: a status like `any` would query the attachments of the drafts
		 * and of the private posts.
		 *
		 * @return array
		 */
		private function get_media_post_status() {
			$defaults = [ 'inherit', 'publish' ];

			/**
			 * Filters the post statuses of the attachments that are queried.
			 *
			 * The filter can narrow the query, the statuses that are not
			 * allowed are ignored. The default is `[ 'inherit', 'publish' ]`.
			 *
			 * @param array $post_status The post statuses of the attachments.
			 */
			$post_status = apply_filters( 'boldblocks_svg_block_svg_post_status', $defaults );

			// The filter is untyped, a string is a list of one status.
			if ( \is_string( $post_status ) ) {
				$post_status = [ $post_status ];
			}

			if ( ! \is_array( $post_status ) ) {
				return $defaults;
			}

			// The order of the defaults is kept, the cache is shared by the
			// requests that use the same statuses.
			$post_status = array_values(
				array_intersect(
					$defaults,
					array_map( 'strval', $post_status )
				)
			);

			return $post_status ? $post_status : $defaults;
		}

		/**
		 * Whether the sanitized media library is cached.
		 *
		 * @return bool
		 */
		private function is_media_cache_enabled() {
			/**
			 * Filters whether the sanitized media library is cached.
			 *
			 * The cache saves reading and sanitizing the SVG files of the media
			 * library on every request. Disable it on the sites that do not want
			 * a transient or have a very small library.
			 *
			 * @param bool $enabled Whether the media library is cached.
			 */
			return (bool) apply_filters( 'boldblocks_svg_block_media_cache_enabled', true );
		}

		/**
		 * Read the cached media library.
		 *
		 * The library is stored either in one transient or, when it is too
		 * large for one entry, in the chunks listed by the manifest.
		 *
		 * @param mixed $cached     The manifest of the cache.
		 * @param array $cache_args The arguments the library was built with.
		 * @return array|null The cached media library, null when the cache is missing or stale.
		 */
		private function read_cached_media_svgs( $cached, $cache_args ) {
			if (
				! \is_array( $cached )
				|| ! isset( $cached['args'] )
				|| $cache_args !== $cached['args']
			) {
				return null;
			}

			if ( isset( $cached['icons'] ) && \is_array( $cached['icons'] ) ) {
				return $cached['icons'];
			}

			if ( ! isset( $cached['chunks'] ) || ! \is_array( $cached['chunks'] ) ) {
				return null;
			}

			$media_svgs = [];

			foreach ( $cached['chunks'] as $chunk_key ) {
				if ( ! \is_string( $chunk_key ) ) {
					return null;
				}

				$chunk = get_transient( $chunk_key );

				if ( ! \is_array( $chunk ) ) {
					return null;
				}

				foreach ( $chunk as $media_svg ) {
					$media_svgs[] = $media_svg;
				}
			}

			return $media_svgs;
		}

		/**
		 * Read and sanitize the SVG images of the media library.
		 *
		 * The attachments whose content is not publicly viewable are skipped:
		 * the shared cache never holds the SVG of a private post.
		 *
		 * @param string|array $post_status   The post status of the attachments.
		 * @param int          $limit         The maximum number of attachments.
		 * @param int          $max_file_size The maximum file size in bytes.
		 * @return array
		 */
		private function build_media_svgs( $post_status, $limit, $max_file_size ) {
			$media_svgs = [];

			$images = get_posts(
				[
					'post_type'              => 'attachment',
					'post_mime_type'         => [ 'image/svg+xml' ],
					'post_status'            => $post_status,
					'posts_per_page'         => $limit,
					'fields'                 => 'all',
					'no_found_rows'          => true,
					'update_post_meta_cache' => true,
					'update_post_term_cache' => false,
				]
			);

			// The visibility of an attachment comes from the post it belongs
			// to, the parents are read in one query.
			$parent_ids = [];

			foreach ( $images as $image ) {
				$parent_id = (int) ( $image->post_parent ?? 0 );

				if ( $parent_id ) {
					$parent_ids[] = $parent_id;
				}
			}

			if ( $parent_ids ) {
				_prime_post_caches( array_unique( $parent_ids ), false, false );
			}

			foreach ( $images as $image ) {
				// The SVG of a private post is not part of the library: the
				// content it belongs to is not publicly viewable.
				if ( ! $this->is_attachment_publicly_viewable( $image ) ) {
					continue;
				}

				$file = get_attached_file( $image->ID );

				if ( ! $file || ! \is_readable( $file ) ) {
					continue;
				}

				$file_size = \filesize( $file );

				if ( false === $file_size || ( $max_file_size > 0 && $file_size > $max_file_size ) ) {
					continue;
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$icon = file_get_contents( $file );

				if ( ! $icon ) {
					continue;
				}

				// The file could have been added without the upload filter, sanitize it again.
				$icon = $this->sanitize_content( $icon );

				if ( ! $icon ) {
					continue;
				}

				$media_svgs[] = [
					'id'         => (int) $image->ID,
					'name'       => $image->post_name,
					'title'      => $image->post_title,
					'icon'       => $icon,
					'categories' => [ 'Media Library' ],
					'provider'   => 'Media Library',
				];
			}

			return $media_svgs;
		}

		/**
		 * Store the sanitized media library in the cache.
		 *
		 * A library that fits the limit is stored in one transient. A larger
		 * library is split into chunks that are listed by a manifest, so the
		 * files of a large library are not read and sanitized again on every
		 * request. A single icon larger than the limit gets an entry of its
		 * own. The limit covers the aggregate of up to 500 files, not one
		 * upload, so the upload limit of WordPress does not bound it.
		 *
		 * @param array $media_svgs The sanitized media library.
		 * @param array $cache_args The arguments the library was built with.
		 * @return void
		 */
		private function cache_media_svgs( $media_svgs, $cache_args ) {
			$payload = [
				'args'  => $cache_args,
				'icons' => $media_svgs,
			];

			/**
			 * Filters the maximum size in bytes of one entry of the media
			 * library cache.
			 *
			 * A library that fits the limit is stored in one transient. A
			 * larger library is split into chunks of this size. Use 0 to
			 * disable the limit.
			 *
			 * @param int $max_bytes Maximum size of one cache entry in bytes.
			 */
			$max_bytes = (int) apply_filters( 'boldblocks_svg_block_media_cache_max_bytes', 4 * MB_IN_BYTES );

			$encoded = wp_json_encode( $payload );

			// A payload that cannot be encoded is not cached, the request
			// that built it still returns the icons.
			if ( false === $encoded ) {
				return;
			}

			$encoded_bytes = \strlen( $encoded );

			// The encoded payload is only needed to size the cache, do not
			// keep a second copy of a large library in memory.
			unset( $encoded );

			// Drop the chunks of the previous cache before the new cache is
			// written, the manifest and the chunks are replaced together.
			$this->delete_cached_media_svgs( get_transient( self::MEDIA_SVGS_CACHE_KEY ) );

			if ( $max_bytes <= 0 || $encoded_bytes <= $max_bytes ) {
				set_transient( self::MEDIA_SVGS_CACHE_KEY, $payload, self::get_media_cache_ttl() );

				return;
			}

			$chunks      = [];
			$chunk       = [];
			$chunk_bytes = 2;

			foreach ( $media_svgs as $media_svg ) {
				$icon = wp_json_encode( $media_svg );

				if ( false === $icon ) {
					return;
				}

				$icon_bytes = \strlen( $icon );
				$separator  = $chunk ? 1 : 0;

				if ( $chunk && $chunk_bytes + $separator + $icon_bytes > $max_bytes ) {
					$chunks[]    = $chunk;
					$chunk       = [];
					$chunk_bytes = 2;
					$separator   = 0;
				}

				$chunk[]      = $media_svg;
				$chunk_bytes += $separator + $icon_bytes;
			}

			if ( $chunk ) {
				$chunks[] = $chunk;
			}

			$chunk_keys = [];

			foreach ( $chunks as $index => $chunk ) {
				$chunk_key = $this->get_media_cache_chunk_key( $cache_args, $index );

				set_transient( $chunk_key, $chunk, self::get_media_cache_ttl() );

				$chunk_keys[] = $chunk_key;
			}

			set_transient(
				self::MEDIA_SVGS_CACHE_KEY,
				[
					'args'   => $cache_args,
					'chunks' => $chunk_keys,
					'count'  => count( $media_svgs ),
				],
				self::get_media_cache_ttl()
			);
		}

		/**
		 * Get the lifetime of the media library cache.
		 *
		 * @return int The lifetime in seconds.
		 */
		private function get_media_cache_ttl() {
			return self::MEDIA_SVGS_CACHE_TTL_HOURS * HOUR_IN_SECONDS;
		}

		/**
		 * Get the transient key of a chunk of the media library cache.
		 *
		 * @param array $cache_args The arguments the library was built with.
		 * @param int   $index      The index of the chunk.
		 * @return string
		 */
		private function get_media_cache_chunk_key( $cache_args, $index ) {
			return self::MEDIA_SVGS_CACHE_KEY . '_' . md5( (string) wp_json_encode( $cache_args ) ) . '_' . $index;
		}

		/**
		 * Delete the chunks listed by a cache manifest.
		 *
		 * @param mixed $cached The manifest of the cache.
		 * @return void
		 */
		private function delete_cached_media_svgs( $cached ) {
			if ( ! \is_array( $cached ) || empty( $cached['chunks'] ) || ! \is_array( $cached['chunks'] ) ) {
				return;
			}

			foreach ( $cached['chunks'] as $chunk_key ) {
				if ( \is_string( $chunk_key ) && '' !== $chunk_key ) {
					delete_transient( $chunk_key );
				}
			}
		}

		/**
		 * Filter the media library with the visibility and the read permission.
		 *
		 * The cached library is shared by the users, the attachments whose
		 * content is not publicly viewable are dropped on every request: a
		 * post that became private after the cache was built is hidden
		 * immediately, the cache does not have to expire first.
		 *
		 * @param array $media_svgs The sanitized media library.
		 * @return array
		 */
		private function filter_media_svgs( $media_svgs ) {
			$visible = [];
			$ids     = [];

			foreach ( $media_svgs as $media_svg ) {
				if ( \is_array( $media_svg ) && isset( $media_svg['id'] ) ) {
					$ids[] = (int) $media_svg['id'];
				}
			}

			// A request served from the cache has no post objects yet, prime
			// them in one query for the read checks below.
			if ( $ids ) {
				_prime_post_caches( $ids, false, false );
			}

			$attachments = [];

			foreach ( $ids as $attachment_id ) {
				$attachment = get_post( $attachment_id );

				if ( $attachment ) {
					$attachments[ $attachment_id ] = $attachment;
				}
			}

			// The visibility of an attachment comes from the post it belongs
			// to, the parents are read in one query too.
			$parent_ids = [];

			foreach ( $attachments as $attachment ) {
				$parent_id = (int) ( $attachment->post_parent ?? 0 );

				if ( $parent_id && ! isset( $attachments[ $parent_id ] ) ) {
					$parent_ids[] = $parent_id;
				}
			}

			if ( $parent_ids ) {
				_prime_post_caches( array_unique( $parent_ids ), false, false );
			}

			foreach ( $media_svgs as $media_svg ) {
				$attachment_id = \is_array( $media_svg ) && isset( $media_svg['id'] ) ? (int) $media_svg['id'] : 0;

				if ( ! $attachment_id || ! isset( $attachments[ $attachment_id ] ) ) {
					continue;
				}

				// Only expose the attachments whose content is publicly
				// viewable: the SVG of a private post is not part of the
				// library, not even for the users that can read the post.
				if ( ! $this->is_attachment_publicly_viewable( $attachments[ $attachment_id ] ) ) {
					continue;
				}

				// Only expose the attachments the current user is allowed to read.
				if ( ! current_user_can( 'read_post', $attachment_id ) ) {
					continue;
				}

				unset( $media_svg['id'] );

				$visible[] = $media_svg;
			}

			return $visible;
		}

		/**
		 * Check whether an attachment can be served in the icon library.
		 *
		 * Attachments use the "inherit" status, so their visibility comes from the
		 * content they are attached to. Any other status is checked on its own.
		 *
		 * @param WP_Post $image Attachment post.
		 * @return bool
		 */
		private function is_attachment_publicly_viewable( $image ) {
			$status = get_post_status( $image );

			if ( 'inherit' === $status ) {
				$parent_id = (int) ( $image->post_parent ?? 0 );

				return 0 === $parent_id || is_post_publicly_viewable( $parent_id );
			}

			return is_post_publicly_viewable( $image );
		}

		/**
		 * Get the signature of the sanitizer and of its allowlists.
		 *
		 * A cached sanitized library is only valid for the sanitizer and the
		 * filters that produced it.
		 *
		 * @return string
		 */
		private function get_sanitizer_signature() {
			$signature = [ (string) \filemtime( __FILE__ ) ];

			if ( class_exists( \enshrined\svgSanitize\Sanitizer::class ) ) {
				$reflection  = new \ReflectionClass( \enshrined\svgSanitize\Sanitizer::class );
				$signature[] = (string) \filemtime( (string) $reflection->getFileName() );
				$signature[] = md5(
					(string) wp_json_encode(
						[
							SVGBlockAllowedTags::getTags(),
							SVGBlockAllowedAttributes::getAttributes(),
						]
					)
				);
			}

			return md5( implode( '|', $signature ) );
		}

		/**
		 * Flush the cached SVG images of the media library.
		 *
		 * The method is hooked to the attachment actions, which pass the
		 * attachment ID, and to the `wp_update_attachment_metadata` filter,
		 * which passes the attachment metadata. A filter callback has to
		 * return the filtered value: returning nothing discards the metadata
		 * of the attachment for every callback that follows.
		 *
		 * @param mixed $data The attachment metadata when the method is called
		 *                    as a filter, the attachment ID when it is called
		 *                    as an action.
		 * @return mixed The metadata unchanged.
		 */
		public function flush_media_svgs_cache( $data = null ) {
			$this->delete_cached_media_svgs( get_transient( self::MEDIA_SVGS_CACHE_KEY ) );

			delete_transient( self::MEDIA_SVGS_CACHE_KEY );

			return $data;
		}

		/**
		 * Add SVG mine types
		 *
		 * @param array $mimes The mimes.
		 * @return array
		 */
		public function mime_types_support_svg( $mimes ) {
			if ( $this->current_user_can_upload_svg() ) {
				$mimes['svg'] = 'image/svg+xml';
			}

			return $mimes;
		}

		/**
		 * Handle SVG uplaod
		 *
		 * @param array $file An array of data for the uploaded file.
		 * @return mixed
		 */
		public function handle_svg_upload( $file ) {
			// Bail if there is no valid file path.
			if ( ! isset( $file['tmp_name'] ) ) {
				return $file;
			}

			$file_name   = isset( $file['name'] ) ? $file['name'] : '';
			$wp_filetype = wp_check_filetype_and_ext( $file['tmp_name'], $file_name );
			$type        = ! empty( $wp_filetype['type'] ) ? $wp_filetype['type'] : '';

			// Handle SVG file.
			if ( 'image/svg+xml' === $type ) {
				// Don't allow upload, if the current user cannot upload SVG.
				if ( ! $this->current_user_can_upload_svg() ) {
					$file['error'] = __(
						'Sorry, you are not allowed to upload SVG files.',
						'svg-block'
					);

					return $file;
				}

				if ( ! $this->sanitize( $file['tmp_name'] ) ) {
					$file['error'] = __(
						"Sorry, this file couldn't be sanitized so for security reasons wasn't uploaded.",
						'svg-block'
					);
				}
			}

			return $file;
		}

		/**
		 * Sanitize the SVG
		 *
		 * @param string $file Temp file path.
		 * @return bool
		 */
		private function sanitize( $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$dirty = file_get_contents( $file );

			if ( false === $dirty ) {
				return false;
			}

			$is_zipped = $this->is_gzipped( $dirty );
			$clean     = $this->sanitize_content( $dirty );

			if ( false === $clean ) {
				return false;
			}

			// Keep the compressed format of the uploaded file. The icon
			// library decodes it and returns the plain markup.
			if ( $is_zipped ) {
				$clean = gzencode( $clean );

				if ( false === $clean ) {
					return false;
				}
			}

			// The file has to hold the sanitized markup, the upload is
			// rejected when it cannot be written.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$written = file_put_contents( $file, $clean );

			if ( false === $written || strlen( $clean ) !== $written ) {
				return false;
			}

			return true;
		}

		/**
		 * Sanitize the SVG content
		 *
		 * A gzipped document is decoded and the plain markup is returned.
		 * The caller that needs the compressed format encodes it again.
		 *
		 * @param string $content The SVG content.
		 * @return string|false
		 */
		private function sanitize_content( $content ) {
			// The sanitizer of the SVG is missing, the content cannot be
			// sanitized, it is never used.
			if ( ! $this->has_sanitizer() ) {
				return false;
			}

			// Is the SVG gzipped?
			$is_zipped = $this->is_gzipped( $content );

			// Decode it, if SVG is zipped.
			if ( $is_zipped ) {
				$content = gzdecode( $content );

				// Bail if decoding fails.
				if ( false === $content ) {
					return false;
				}
			}

			$this->sanitizer->setAllowedTags( new SVGBlockAllowedTags() );
			$this->sanitizer->setAllowedAttrs( new SVGBlockAllowedAttributes() );

			$clean = $this->sanitizer->sanitize( $content );

			// The sanitizer returns an empty string for empty input, an
			// empty document must never be accepted as a valid upload.
			if ( ! \is_string( $clean ) || '' === trim( $clean ) ) {
				return false;
			}

			// A gzipped SVG is returned as plain markup: the markup is
			// embedded in a page and encoded as JSON, a compressed payload is
			// neither usable by the editor nor valid JSON.
			return $clean;
		}

		/**
		 * Is gzipped?
		 *
		 * @param string $content The content.
		 * @return boolean
		 */
		private function is_gzipped( $content ) {
			// phpcs:disable Generic.Strings.UnnecessaryStringConcat.Found
			if ( function_exists( 'mb_strpos' ) ) {
				return 0 === mb_strpos( $content, "\x1f" . "\x8b" . "\x08" );
			} else {
				return 0 === strpos( $content, "\x1f" . "\x8b" . "\x08" );
			}
			// phpcs:enable
		}

		/**
		 * Enqueue the styles that display SVG images in the media library.
		 *
		 * @param string $hook_suffix The hook suffix of the current admin page.
		 * @return void
		 */
		public function enqueue_svg_thumb_style( $hook_suffix = '' ) {
			if ( ! \in_array( $hook_suffix, [ 'upload.php', 'post.php', 'post-new.php' ], true ) ) {
				return;
			}

			$handle = 'boldblocks-svg-block-admin';

			wp_register_style( $handle, false, [], (string) \filemtime( __FILE__ ) );
			wp_enqueue_style( $handle );
			wp_add_inline_style(
				$handle,
				'.wp-list-table .media-icon img[src$=".svg"], .editor-post-featured-image img[src$=".svg"] {
					width: 100% !important;
					height: auto !important;
				}'
			);
		}

		/**
		 * Generate width/height for uploaded SVG images
		 * https://css-tricks.com/snippets/wordpress/allow-svg-through-wordpress-media-uploader/#comment-1606112
		 *
		 * @param mixed $data Metadata for uploaded image.
		 * @param int   $id   The attachment id.
		 * @return mixed
		 */
		public function update_svg_metadata( $data, $id ) {
			// The metadata is not an array, it is not an image metadata
			// payload, return it unchanged instead of auto-vivifying it.
			if ( ! \is_array( $data ) ) {
				return $data;
			}

			// Filter makes sure that the post is an attachment.
			$attachment = get_post( $id );

			if ( ! $attachment ) {
				return $data;
			}

			// The attachment mime_type.
			$mime_type = $attachment->post_mime_type;

			// If the attachment is an svg.
			if ( 'image/svg+xml' === $mime_type ) {
				// If the svg metadata are empty or the width is empty or the height is empty, then get the attributes from xml.
				if ( empty( $data ) || empty( $data['width'] ) || empty( $data['height'] ) ) {
					$file = get_attached_file( $id );

					if ( ! $file || ! \is_readable( $file ) ) {
						return $data;
					}

					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					$contents = file_get_contents( $file );

					if ( false === $contents ) {
						return $data;
					}

					$xml = $this->parse_xml( $contents );

					if ( $xml ) {
						$attr    = $xml->attributes();
						$viewbox = $this->parse_view_box( (string) ( $attr['viewBox'] ?? '' ) );
						$width   = $this->parse_dimension( isset( $attr['width'] ) ? (string) $attr['width'] : '' );
						$height  = $this->parse_dimension( isset( $attr['height'] ) ? (string) $attr['height'] : '' );

						if ( null === $width && 4 === count( $viewbox ) ) {
							$width = $this->parse_dimension( $viewbox[2] );
						}

						if ( null === $height && 4 === count( $viewbox ) ) {
							$height = $this->parse_dimension( $viewbox[3] );
						}

						if ( null !== $width ) {
							$data['width'] = $width;
						}

						if ( null !== $height ) {
							$data['height'] = $height;
						}
					}
				}
			}

			return $data;
		}

		/**
		 * Parse an SVG dimension.
		 *
		 * Only absolute values are stored as pixels, a percentage or a
		 * relative unit does not describe the intrinsic size of the image.
		 *
		 * @param string $value The value of the dimension attribute.
		 * @return int|null
		 */
		private function parse_dimension( $value ) {
			if ( ! preg_match( '/^\s*(\d+(?:\.\d+)?)\s*(?:px)?\s*$/i', (string) $value, $matches ) ) {
				return null;
			}

			$number = (int) round( (float) $matches[1] );

			return $number > 0 ? $number : null;
		}

		/**
		 * Parse the SVG XML content
		 *
		 * @param string $contents The SVG content.
		 * @return \SimpleXMLElement|false
		 */
		private function parse_xml( $contents ) {
			// Collect the parse errors instead of printing them.
			$use_internal_errors = libxml_use_internal_errors( true );

			$xml = simplexml_load_string( $contents, 'SimpleXMLElement', LIBXML_NONET );

			libxml_clear_errors();
			libxml_use_internal_errors( $use_internal_errors );

			return $xml;
		}

		/**
		 * Parse the viewBox value
		 *
		 * The viewBox attribute allows whitespace and/or comma separators.
		 *
		 * @param string $view_box The viewBox value.
		 * @return array
		 */
		private function parse_view_box( $view_box ) {
			$parts = preg_split( '/[\s,]+/', trim( $view_box ) );

			if ( 4 !== count( $parts ) ) {
				return [];
			}

			return $parts;
		}

		/**
		 * Check whether current user can upload SVG or not
		 *
		 * @return boolean
		 */
		private function current_user_can_upload_svg() {
			// The user needs the capability to upload files.
			if ( ! current_user_can( 'upload_files' ) ) {
				return false;
			}

			// A super admin can upload SVG files on every site.
			if ( is_super_admin() ) {
				return true;
			}

			// The legacy filter is kept for backward compatibility, the
			// prefixed filter is the canonical one.
			$upload_roles = apply_filters( 'svg_block_upload_roles', [ 'administrator' ] );
			$upload_roles = apply_filters( 'boldblocks_svg_block_upload_roles', $upload_roles );

			// Filters are untyped, a string is a list of one role.
			$upload_roles = \is_array( $upload_roles ) ? $upload_roles : (array) $upload_roles;

			$user               = wp_get_current_user();
			$current_user_roles = isset( $user->roles ) ? (array) $user->roles : [];

			return (bool) array_intersect( $upload_roles, $current_user_roles );
		}
	}

	// Kick start.
	IconLibrary::get_instance()->run();
endif;
