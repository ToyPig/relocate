<?php
/**
 * Change bundles: changed files plus chosen posts, menus and settings.
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds change bundles on the sending site.
 */
class Relocate_Changes {

	const BASELINE = 'relocate_baseline';
	const FORMAT   = 1;

	/**
	 * Post meta key that matches a post across sites.
	 */
	const UID_META = '_relocate_uid';

	/**
	 * Settings groups that can be sent.
	 *
	 * @return array<string,string>
	 */
	public static function option_groups() {
		return array(
			'identity'   => __( 'Site title and tagline', 'toypig-relocate' ),
			'reading'    => __( 'Homepage and posts page (Settings → Reading)', 'toypig-relocate' ),
			'permalinks' => __( 'Permalink structure', 'toypig-relocate' ),
			'customizer' => __( 'Customizer settings for the active theme (logo, footer details…)', 'toypig-relocate' ),
			'site_icon'  => __( 'Site icon', 'toypig-relocate' ),
		);
	}

	/**
	 * The options each settings group may change on the receiving site.
	 * Anything else in a bundle is ignored. The customizer group is limited
	 * to the active theme's mods instead (custom_logo is its only ref).
	 *
	 * @return array<string,array{values:string[],refs:string[]}>
	 */
	public static function option_group_keys() {
		return array(
			'identity'   => array(
				'values' => array( 'blogname', 'blogdescription' ),
				'refs'   => array(),
			),
			'reading'    => array(
				'values' => array( 'show_on_front', 'posts_per_page' ),
				'refs'   => array( 'page_on_front', 'page_for_posts' ),
			),
			'permalinks' => array(
				'values' => array( 'permalink_structure', 'category_base', 'tag_base' ),
				'refs'   => array(),
			),
			'customizer' => array(
				'values' => array(),
				'refs'   => array( 'custom_logo' ),
			),
			'site_icon'  => array(
				'values' => array(),
				'refs'   => array( 'site_icon' ),
			),
		);
	}

	/**
	 * Selectable file areas. Each maps to a folder through Relocate_Paths.
	 *
	 * @return array<string,string> area => label
	 */
	public static function areas() {
		$areas  = array();
		$active = array( get_stylesheet(), get_template() );
		foreach ( wp_get_themes() as $slug => $theme ) {
			/* translators: %s: theme name */
			$areas[ 'themes/' . $slug ] = sprintf( __( 'Theme: %s', 'toypig-relocate' ), $theme->get( 'Name' ) ) . ( in_array( $slug, $active, true ) ? ' ' . __( '(active)', 'toypig-relocate' ) : '' );
		}
		$self = dirname( plugin_basename( RELOCATE_FILE ) );
		foreach ( (array) glob( Relocate_Paths::plugins_dir() . '/*', GLOB_ONLYDIR ) as $dir ) {
			$slug = basename( $dir );
			if ( $slug === $self ) {
				continue; // Never overwrite the receiver while it runs.
			}
			/* translators: %s: plugin folder */
			$areas[ 'plugins/' . $slug ] = sprintf( __( 'Plugin: %s', 'toypig-relocate' ), $slug );
		}
		$areas['uploads'] = __( 'Media library files (uploads)', 'toypig-relocate' );
		if ( is_dir( Relocate_Paths::mu_plugins_dir() ) ) {
			$areas['mu-plugins'] = __( 'Must-use plugins', 'toypig-relocate' );
		}
		return $areas;
	}

	/**
	 * Files in an area, as area paths (e.g. "themes/foo/style.css").
	 *
	 * @param string $area Area.
	 * @return string[]
	 */
	public static function area_files( $area ) {
		$area = trim( $area, '/' );
		$dir  = Relocate_Paths::area_dir( $area );
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return array();
		}
		$excludes = Relocate_Storage::excludes_within( $dir );
		if ( 'uploads' !== $area && Relocate_Paths::is_within( Relocate_Paths::uploads_dir(), $dir ) ) {
			// Uploads nested in another area are their own area.
			$inner = substr( Relocate_Paths::uploads_dir(), strlen( $dir ) + 1 );
			if ( false !== $inner && '' !== $inner ) {
				$excludes[] = $inner;
			}
		}
		$files = array_map(
			function ( $f ) use ( $area ) {
				return $area . '/' . $f;
			},
			Relocate_Files::walk( $dir, $excludes )
		);
		return array_values(
			array_filter(
				$files,
				function ( $f ) {
					return ! Relocate_Storage::is_storage( $f );
				}
			)
		);
	}

	/**
	 * Hashes of files in areas.
	 *
	 * @param string[] $areas Areas.
	 * @return array<string,string> rel => md5
	 */
	public static function hashes( array $areas ) {
		$out = array();
		foreach ( $areas as $area ) {
			foreach ( self::area_files( $area ) as $rel ) {
				$out[ $rel ] = md5_file( Relocate_Paths::to_abs( $rel ) );
			}
		}
		return $out;
	}

	/**
	 * The stored baseline.
	 *
	 * @return array{time:string,files:array<string,string>}
	 */
	public static function baseline() {
		$b = get_option( self::BASELINE, array() );
		return array(
			'time'  => isset( $b['time'] ) ? $b['time'] : '',
			'files' => isset( $b['files'] ) && is_array( $b['files'] ) ? $b['files'] : array(),
		);
	}

	/**
	 * Records the current state as "already on the other site".
	 *
	 * @param string[]|null $areas Areas to record; null = all.
	 */
	public static function record_baseline( $areas = null ) {
		$current = self::baseline();
		$areas   = null === $areas ? array_keys( self::areas() ) : $areas;
		$files   = $current['files'];
		foreach ( $areas as $area ) {
			foreach ( array_keys( $files ) as $rel ) {
				if ( 0 === strpos( $rel, rtrim( $area, '/' ) . '/' ) ) {
					unset( $files[ $rel ] );
				}
			}
		}
		$files = array_merge( $files, self::hashes( $areas ) );
		update_option(
			self::BASELINE,
			array(
				'time'  => current_time( 'mysql', true ),
				'files' => $files,
			),
			false
		);
	}

	/**
	 * Changed and deleted files in areas since the baseline.
	 *
	 * @param string[] $areas Areas.
	 * @param bool     $all   Treat every file as changed.
	 * @return array{changed:string[],deleted:string[]}
	 */
	public static function file_changes( array $areas, $all = false ) {
		$base    = self::baseline()['files'];
		$now     = self::hashes( $areas );
		$changed = array();
		foreach ( $now as $rel => $hash ) {
			if ( $all || ! isset( $base[ $rel ] ) || $base[ $rel ] !== $hash ) {
				$changed[] = $rel;
			}
		}
		$deleted = array();
		foreach ( array_keys( $base ) as $rel ) {
			// Files that still exist but are now ignored are not deletions.
			$abs = Relocate_Paths::to_abs( $rel );
			if ( isset( $now[ $rel ] ) || ( '' !== $abs && file_exists( $abs ) ) ) {
				continue;
			}
			foreach ( $areas as $area ) {
				if ( 0 === strpos( $rel, rtrim( $area, '/' ) . '/' ) ) {
					$deleted[] = $rel;
					break;
				}
			}
		}
		return compact( 'changed', 'deleted' );
	}

	/**
	 * Post types offered for sending.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$types = get_post_types( array( 'show_ui' => true ) );
		$types = array_diff( $types, array( 'attachment', 'nav_menu_item', 'revision', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_font_family', 'wp_font_face' ) );
		return array_values( array_unique( array_merge( $types, array( 'wp_block', 'wp_navigation' ) ) ) );
	}

	/**
	 * Recently edited posts for the picker.
	 *
	 * @param int $limit Max posts.
	 * @return WP_Post[]
	 */
	public static function recent_posts( $limit = 150 ) {
		return get_posts(
			array(
				'post_type'      => self::post_types(),
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => $limit,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);
	}

	/**
	 * Stable id shared by the same post on both sites.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public static function uid( $post_id ) {
		$uid = get_post_meta( $post_id, self::UID_META, true );
		if ( ! $uid ) {
			$uid = wp_generate_uuid4();
			update_post_meta( $post_id, self::UID_META, $uid );
		}
		return $uid;
	}

	/**
	 * Reference to a post that the receiver can resolve.
	 *
	 * @param int $post_id Post id.
	 * @return array|null
	 */
	public static function ref( $post_id ) {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post ) {
			return null;
		}
		$ref = array(
			'uid'  => self::uid( $post->ID ),
			'id'   => $post->ID,
			'type' => $post->post_type,
			'slug' => $post->post_name,
			'path' => is_post_type_hierarchical( $post->post_type ) ? get_page_uri( $post ) : $post->post_name,
		);
		if ( 'attachment' === $post->post_type ) {
			$ref['file'] = get_post_meta( $post->ID, '_wp_attached_file', true );
		}
		return $ref;
	}

	/**
	 * Builds a bundle zip.
	 *
	 * @param array $opts {
	 *     What to send.
	 *
	 *     @type string[] $areas     File areas.
	 *     @type bool     $all_files Send all files in areas.
	 *     @type int[]    $posts     Post ids.
	 *     @type int[]    $menus     Menu term ids.
	 *     @type string[] $options   Option groups.
	 * }
	 * @return array{path:string,summary:array,areas:string[]}
	 * @throws RuntimeException On failure.
	 */
	public static function build( array $opts ) {
		Relocate_Storage::long_job();
		$opts = wp_parse_args(
			$opts,
			array(
				'areas'     => array(),
				'all_files' => false,
				'posts'     => array(),
				'menus'     => array(),
				'options'   => array(),
			)
		);

		$valid_areas = array_keys( self::areas() );
		$areas       = array_values( array_intersect( array_map( 'strval', (array) $opts['areas'] ), $valid_areas ) );
		$files       = self::file_changes( $areas, (bool) $opts['all_files'] );
		$extra_files = array();

		// Posts, plus everything they point at.
		$queue    = array_map( 'intval', (array) $opts['posts'] );
		$included = array();
		$posts    = array();
		while ( $queue ) {
			$id = array_shift( $queue );
			if ( isset( $included[ $id ] ) ) {
				continue;
			}
			$post = get_post( $id );
			if ( ! $post || in_array( $post->post_type, array( 'revision', 'nav_menu_item' ), true ) ) {
				continue;
			}
			$included[ $id ] = true;
			$payload         = self::export_post( $post );
			$posts[]         = $payload;
			foreach ( $payload['_depends'] as $dep ) {
				if ( ! isset( $included[ $dep ] ) ) {
					$queue[] = $dep;
				}
			}
			if ( 'attachment' === $post->post_type ) {
				$extra_files = array_merge( $extra_files, self::attachment_files( $post->ID ) );
			}
		}

		// Menus.
		$menus = array();
		foreach ( array_map( 'intval', (array) $opts['menus'] ) as $menu_id ) {
			$menu = self::export_menu( $menu_id );
			if ( $menu ) {
				$menus[] = $menu;
			}
		}

		// Settings.
		$options = array();
		foreach ( array_intersect( (array) $opts['options'], array_keys( self::option_groups() ) ) as $group ) {
			$options[ $group ] = self::export_option_group( $group );
			foreach ( array( 'custom_logo', 'site_icon' ) as $att_key ) {
				if ( isset( $options[ $group ]['refs'][ $att_key ]['id'] ) ) {
					$att = (int) $options[ $group ]['refs'][ $att_key ]['id'];
					if ( ! isset( $included[ $att ] ) && get_post( $att ) ) {
						$included[ $att ] = true;
						$payload          = self::export_post( get_post( $att ) );
						$posts[]          = $payload;
						$extra_files      = array_merge( $extra_files, self::attachment_files( $att ) );
					}
				}
			}
		}

		foreach ( $posts as &$p ) {
			unset( $p['_depends'] );
		}
		unset( $p );

		$all_files = array_values( array_unique( array_merge( $files['changed'], $extra_files ) ) );

		$bundle = array(
			'format'         => self::FORMAT,
			'plugin_version' => RELOCATE_VERSION,
			'created'        => gmdate( 'c' ),
			'source_home'    => home_url(),
			'source_abspath' => Relocate_Paths::wp_root(),
			'stylesheet'     => get_stylesheet(),
			'files'          => $all_files,
			'deleted'        => $files['deleted'],
			'posts'          => $posts,
			'menus'          => $menus,
			'options'        => $options,
		);

		$path = Relocate_Storage::path( 'changes_' . gmdate( 'Ymd-His' ) . '_' . Relocate_Files::token( 4 ) . '.zip' );
		$zip  = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( esc_html__( 'Could not create the bundle file.', 'toypig-relocate' ) );
		}
		$zip->addFromString( 'bundle.json', wp_json_encode( $bundle, JSON_UNESCAPED_SLASHES ) );
		$map = array();
		foreach ( $all_files as $rel ) {
			$abs = Relocate_Paths::to_abs( $rel );
			if ( '' !== $abs ) {
				$map[ 'files/' . $rel ] = $abs;
			}
		}
		Relocate_Files::add_map( $zip, $map );
		if ( ! $zip->close() ) {
			throw new RuntimeException( esc_html__( 'Could not finish writing the bundle.', 'toypig-relocate' ) );
		}

		return array(
			'path'    => $path,
			'areas'   => $areas,
			'summary' => array(
				'files'   => count( $all_files ),
				'deleted' => count( $files['deleted'] ),
				'posts'   => count( $posts ),
				'menus'   => count( $menus ),
				'options' => count( $options ),
			),
		);
	}

	/**
	 * Files that belong to an attachment, as area paths ("uploads/...").
	 *
	 * @param int $id Attachment id.
	 * @return string[]
	 */
	public static function attachment_files( $id ) {
		$file = get_post_meta( $id, '_wp_attached_file', true );
		if ( ! $file ) {
			return array();
		}
		$base   = Relocate_Paths::uploads_dir();
		$prefix = 'uploads/';
		$dir    = dirname( $file );
		$dir    = '.' === $dir ? '' : $dir . '/';
		$list   = array( $file );
		$meta   = wp_get_attachment_metadata( $id );
		if ( is_array( $meta ) ) {
			if ( ! empty( $meta['original_image'] ) ) {
				$list[] = $dir . $meta['original_image'];
			}
			if ( ! empty( $meta['sizes'] ) ) {
				foreach ( $meta['sizes'] as $size ) {
					if ( ! empty( $size['file'] ) ) {
						$list[] = $dir . $size['file'];
					}
				}
			}
		}
		$out = array();
		foreach ( array_unique( $list ) as $rel ) {
			if ( is_file( $base . '/' . $rel ) ) {
				$out[] = $prefix . $rel;
			}
		}
		return $out;
	}

	/**
	 * Serializes one post.
	 *
	 * @param WP_Post $post Post.
	 * @return array
	 */
	public static function export_post( WP_Post $post ) {
		$skip_meta = array( '_edit_lock', '_edit_last', self::UID_META, '_thumbnail_id', '_wp_old_slug', '_wp_old_date', '_encloseme', '_pingme', '_wp_trash_meta_status', '_wp_trash_meta_time' );
		$meta      = array();
		foreach ( get_post_meta( $post->ID ) as $key => $values ) {
			if ( in_array( $key, $skip_meta, true ) ) {
				continue;
			}
			$meta[ $key ] = array_map( 'maybe_unserialize', $values );
		}

		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
			$list = wp_get_object_terms( $post->ID, $tax );
			if ( is_wp_error( $list ) || ! $list ) {
				continue;
			}
			foreach ( $list as $term ) {
				$parent          = $term->parent ? get_term( $term->parent, $tax ) : null;
				$terms[ $tax ][] = array(
					'slug'   => $term->slug,
					'name'   => $term->name,
					'parent' => $parent && ! is_wp_error( $parent ) ? $parent->slug : '',
				);
			}
		}

		$author  = get_userdata( (int) $post->post_author );
		$thumb   = (int) get_post_thumbnail_id( $post );
		$depends = self::referenced_ids( $post->post_content );
		if ( $thumb ) {
			$depends[] = $thumb;
		}

		return array(
			'source_id'      => $post->ID,
			'uid'            => self::uid( $post->ID ),
			'type'           => $post->post_type,
			'slug'           => $post->post_name,
			'status'         => $post->post_status,
			'title'          => $post->post_title,
			'content'        => $post->post_content,
			'excerpt'        => $post->post_excerpt,
			'date'           => $post->post_date,
			'date_gmt'       => $post->post_date_gmt,
			'menu_order'     => (int) $post->menu_order,
			'comment_status' => $post->comment_status,
			'ping_status'    => $post->ping_status,
			'password'       => $post->post_password,
			'mime_type'      => $post->post_mime_type,
			'author'         => $author ? $author->user_login : '',
			'parent'         => $post->post_parent ? self::ref( $post->post_parent ) : null,
			'thumbnail'      => $thumb ? self::ref( $thumb ) : null,
			'meta'           => $meta,
			'terms'          => $terms,
			'_depends'       => array_values( array_unique( array_filter( $depends ) ) ),
		);
	}

	/**
	 * Post ids referenced by blocks and image classes in content.
	 *
	 * @param string $content Content.
	 * @return int[]
	 */
	public static function referenced_ids( $content ) {
		$ids = array();
		if ( preg_match_all( '/wp-image-(\d+)/', $content, $m ) ) {
			$ids = array_merge( $ids, $m[1] );
		}
		if ( preg_match_all( '/"(?:id|ref|mediaId)":(\d+)/', $content, $m ) ) {
			$ids = array_merge( $ids, $m[1] );
		}
		$out = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$type = get_post_type( $id );
			if ( in_array( $type, array( 'attachment', 'wp_block', 'wp_navigation' ), true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Serializes a classic menu with its items and locations.
	 *
	 * @param int $menu_id Menu term id.
	 * @return array|null
	 */
	public static function export_menu( $menu_id ) {
		$menu = wp_get_nav_menu_object( $menu_id );
		if ( ! $menu ) {
			return null;
		}
		$locations = array();
		foreach ( (array) get_nav_menu_locations() as $location => $id ) {
			if ( (int) $id === (int) $menu->term_id ) {
				$locations[] = $location;
			}
		}
		$items = array();
		foreach ( (array) wp_get_nav_menu_items( $menu->term_id, array( 'post_status' => 'any' ) ) as $item ) {
			$entry = array(
				'source_id'   => (int) $item->ID,
				'parent'      => (int) $item->menu_item_parent,
				'position'    => (int) $item->menu_order,
				'type'        => $item->type,
				'object'      => $item->object,
				'title'       => get_post_field( 'post_title', $item->ID, 'raw' ),
				'url'         => 'custom' === $item->type ? $item->url : '',
				'target'      => $item->target,
				'attr_title'  => $item->attr_title,
				'description' => get_post_field( 'post_content', $item->ID, 'raw' ),
				'classes'     => implode( ' ', array_filter( (array) $item->classes ) ),
				'xfn'         => $item->xfn,
				'ref'         => null,
				'term'        => null,
			);
			if ( 'post_type' === $item->type ) {
				$entry['ref'] = self::ref( (int) $item->object_id );
			} elseif ( 'taxonomy' === $item->type ) {
				$term          = get_term( (int) $item->object_id, $item->object );
				$entry['term'] = $term && ! is_wp_error( $term ) ? $term->slug : null;
			}
			$items[] = $entry;
		}
		return array(
			'name'      => $menu->name,
			'slug'      => $menu->slug,
			'locations' => $locations,
			'items'     => $items,
		);
	}

	/**
	 * Serializes an option group.
	 *
	 * @param string $group Group.
	 * @return array{values:array,refs:array}
	 */
	public static function export_option_group( $group ) {
		$values = array();
		$refs   = array();
		switch ( $group ) {
			case 'identity':
				$values = array(
					'blogname'        => get_option( 'blogname' ),
					'blogdescription' => get_option( 'blogdescription' ),
				);
				break;
			case 'reading':
				$values = array(
					'show_on_front'  => get_option( 'show_on_front' ),
					'posts_per_page' => get_option( 'posts_per_page' ),
				);
				$refs   = array(
					'page_on_front'  => self::ref( (int) get_option( 'page_on_front' ) ),
					'page_for_posts' => self::ref( (int) get_option( 'page_for_posts' ) ),
				);
				break;
			case 'permalinks':
				$values = array(
					'permalink_structure' => get_option( 'permalink_structure' ),
					'category_base'       => get_option( 'category_base' ),
					'tag_base'            => get_option( 'tag_base' ),
				);
				break;
			case 'customizer':
				$mods = get_theme_mods();
				$mods = is_array( $mods ) ? $mods : array();
				unset( $mods['nav_menu_locations'], $mods['custom_css_post_id'], $mods['custom_logo'] );
				$values = $mods;
				$refs   = array( 'custom_logo' => self::ref( (int) get_theme_mod( 'custom_logo' ) ) );
				break;
			case 'site_icon':
				$refs = array( 'site_icon' => self::ref( (int) get_option( 'site_icon' ) ) );
				break;
		}
		return compact( 'values', 'refs' );
	}
}
