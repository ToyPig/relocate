<?php
/**
 * Applies change bundles on the receiving site.
 *
 * Only what the bundle lists is touched. Users, comments and any content
 * that exists only on this site are left alone.
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Applies a bundle.
 */
class Relocate_Receiver {

	/**
	 * Source post id => local post id.
	 *
	 * @var array<int,int>
	 */
	private $map = array();

	/**
	 * Report lines.
	 *
	 * @var string[]
	 */
	private $log = array();

	/**
	 * Warnings.
	 *
	 * @var string[]
	 */
	private $warnings = array();

	/**
	 * URL/path replacer.
	 *
	 * @var Relocate_Search_Replace
	 */
	private $replacer;

	/**
	 * Applies a bundle file.
	 *
	 * @param string $path Bundle zip.
	 * @return array{log:string[],warnings:string[]}
	 */
	public static function apply_file( $path ) {
		$receiver = new self();
		return $receiver->apply( $path );
	}

	/**
	 * Applies a bundle file.
	 *
	 * @param string $path Bundle zip.
	 * @return array{log:string[],warnings:string[]}
	 * @throws RuntimeException On a bad bundle.
	 */
	public function apply( $path ) {
		Relocate_Storage::long_job();

		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			throw new RuntimeException( esc_html__( 'The bundle could not be opened.', 'toypig-relocate' ) );
		}
		$bundle = json_decode( (string) $zip->getFromName( 'bundle.json' ), true );
		if ( ! is_array( $bundle ) || ! isset( $bundle['format'] ) ) {
			$zip->close();
			throw new RuntimeException( esc_html__( 'This is not a Relocate change bundle.', 'toypig-relocate' ) );
		}
		if ( (int) $bundle['format'] > Relocate_Changes::FORMAT ) {
			$zip->close();
			throw new RuntimeException( esc_html__( 'The bundle was made by a newer Relocate. Update the plugin on this site first.', 'toypig-relocate' ) );
		}

		$this->replacer = new Relocate_Search_Replace(
			Relocate_Search_Replace::build_pairs( $bundle['source_home'], home_url(), $bundle['source_abspath'], Relocate_Paths::wp_root() )
		);

		// Content is trusted (signed or uploaded by an admin): keep it as sent.
		kses_remove_filters();
		if ( ! get_current_user_id() ) {
			$admins = get_users(
				array(
					'role'   => 'administrator',
					'number' => 1,
					'fields' => 'ID',
				)
			);
			if ( $admins ) {
				wp_set_current_user( (int) $admins[0] );
			}
		}

		$this->apply_files( $zip, $bundle );
		$zip->close();

		$this->apply_posts( isset( $bundle['posts'] ) ? $bundle['posts'] : array() );
		$this->apply_menus( isset( $bundle['menus'] ) ? $bundle['menus'] : array() );
		$this->apply_options( isset( $bundle['options'] ) ? $bundle['options'] : array(), $bundle );

		flush_rewrite_rules( false );
		wp_cache_flush();

		/* translators: %s: source site address */
		array_unshift( $this->log, sprintf( __( 'Changes from %s applied.', 'toypig-relocate' ), $bundle['source_home'] ) );
		return array(
			'log'      => $this->log,
			'warnings' => $this->warnings,
		);
	}

	/**
	 * Writes and deletes files.
	 *
	 * @param ZipArchive $zip    Bundle.
	 * @param array      $bundle Bundle data.
	 */
	private function apply_files( ZipArchive $zip, array $bundle ) {
		$self    = dirname( plugin_basename( RELOCATE_FILE ) );
		$listed  = isset( $bundle['files'] ) ? (array) $bundle['files'] : array();
		$by_area = array();
		foreach ( $listed as $rel ) {
			$split = Relocate_Paths::split( $rel );
			if ( $split && '' !== $split[1] && ! self::is_protected( $split[0], $split[1], $self ) ) {
				$by_area[ $split[0] ][ $split[1] ] = true;
			}
		}

		// Each area is written to the folder WordPress reports for it on this site.
		$count   = 0;
		$skipped = array();
		foreach ( $by_area as $area => $allowed ) {
			$dest = Relocate_Paths::area_dir( $area );
			if ( '' === $dest ) {
				continue;
			}
			$prefix  = 'files/' . $area . '/';
			$count  += Relocate_Files::extract(
				$zip,
				$dest,
				function ( $entry ) use ( $prefix, $allowed, $dest ) {
					if ( 0 !== strpos( $entry, $prefix ) ) {
						return null;
					}
					$inner = substr( $entry, strlen( $prefix ) );
					if ( ! isset( $allowed[ $inner ] ) || Relocate_Storage::is_storage( $inner ) || Relocate_Storage::is_excluded( $dest . '/' . $inner ) ) {
						return null;
					}
					return $inner;
				},
				$area_skipped
			);
			foreach ( $area_skipped as $inner ) {
				$skipped[] = $area . '/' . $inner;
			}
		}

		$deleted = 0;
		foreach ( isset( $bundle['deleted'] ) ? (array) $bundle['deleted'] : array() as $rel ) {
			$split = Relocate_Paths::split( $rel );
			if ( ! $split || '' === $split[1] || self::is_protected( $split[0], $split[1], $self ) ) {
				continue;
			}
			$root = Relocate_Paths::area_dir( $split[0] );
			$path = $root . '/' . $split[1];
			if ( '' === $root || Relocate_Storage::is_excluded( $path ) ) {
				continue;
			}
			if ( Relocate_Files::is_safe_file( $path, $root ) ) {
				wp_delete_file( $path );
				++$deleted;
			} elseif ( is_link( $path ) ) {
				$skipped[] = $rel;
			}
		}

		if ( $count || $deleted ) {
			/* translators: 1: files written, 2: files deleted */
			$this->log[] = sprintf( __( 'Files: %1$d written, %2$d deleted.', 'toypig-relocate' ), $count, $deleted );
		}
		if ( $skipped ) {
			/* translators: %s: list of files */
			$this->warnings[] = sprintf( __( 'Left alone because a symbolic link is in the way: %s', 'toypig-relocate' ), implode( ', ', array_slice( $skipped, 0, 20 ) ) . ( count( $skipped ) > 20 ? ' …' : '' ) );
		}
	}

	/**
	 * Whether a file must never be written or deleted by a bundle.
	 *
	 * @param string $area  Area.
	 * @param string $inner Path inside the area.
	 * @param string $self  This plugin's folder name.
	 * @return bool
	 */
	private static function is_protected( $area, $inner, $self ) {
		// Never overwrite the receiver while it runs.
		return ( 'plugins' === $area && 0 === strpos( $inner . '/', $self . '/' ) ) || Relocate_Storage::is_storage( $inner );
	}

	/**
	 * Finds the local post for a reference.
	 *
	 * @param array|null $ref Reference from Relocate_Changes::ref().
	 * @return int
	 */
	private function resolve( $ref ) {
		if ( ! is_array( $ref ) ) {
			return 0;
		}
		if ( ! empty( $ref['id'] ) && isset( $this->map[ (int) $ref['id'] ] ) ) {
			return $this->map[ (int) $ref['id'] ];
		}
		$found = $this->find_post( $ref['uid'] ?? '', $ref['type'] ?? '', $ref['slug'] ?? '', $ref['path'] ?? '', $ref['file'] ?? '' );
		if ( $found && ! empty( $ref['id'] ) ) {
			$this->map[ (int) $ref['id'] ] = $found;
		}
		return $found;
	}

	/**
	 * Looks a post up by uid, attachment file or slug.
	 *
	 * @param string $uid  Shared uid.
	 * @param string $type Post type.
	 * @param string $slug Slug.
	 * @param string $path Hierarchical path.
	 * @param string $file Attached file.
	 * @return int
	 */
	private function find_post( $uid, $type, $slug, $path = '', $file = '' ) {
		global $wpdb;
		if ( $uid ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_type <> 'revision' LIMIT 1", Relocate_Changes::UID_META, $uid ) );
			if ( $id ) {
				return $id;
			}
		}
		if ( 'attachment' === $type && $file ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $file ) );
			if ( $id ) {
				return $id;
			}
		}
		if ( $type && $path && is_post_type_hierarchical( $type ) ) {
			$post = get_page_by_path( $path, OBJECT, $type );
			if ( $post ) {
				return (int) $post->ID;
			}
		}
		if ( $type && $slug && 'attachment' !== $type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name = %s AND post_status NOT IN ('trash','auto-draft','inherit') ORDER BY ID LIMIT 1", $type, $slug ) );
			if ( $id ) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * Creates or updates posts, then links parents, images and block references.
	 *
	 * @param array $posts Post payloads.
	 */
	private function apply_posts( array $posts ) {
		if ( ! $posts ) {
			return;
		}
		// Attachments first so content can point at them.
		usort(
			$posts,
			function ( $a, $b ) {
				return ( 'attachment' === $b['type'] ) <=> ( 'attachment' === $a['type'] );
			}
		);

		$created = 0;
		$updated = 0;
		foreach ( $posts as $p ) {
			$existing = $this->find_post( $p['uid'], $p['type'], $p['slug'], '', isset( $p['meta']['_wp_attached_file'][0] ) ? $p['meta']['_wp_attached_file'][0] : '' );
			$id       = $this->save_post( $p, $existing );
			if ( ! $id ) {
				continue;
			}
			$this->map[ (int) $p['source_id'] ] = $id;
			$existing ? ++$updated : ++$created;
		}

		foreach ( $posts as $p ) {
			$id = isset( $this->map[ (int) $p['source_id'] ] ) ? $this->map[ (int) $p['source_id'] ] : 0;
			if ( ! $id ) {
				continue;
			}
			$update = array();
			$parent = $p['parent'] ? $this->resolve( $p['parent'] ) : 0;
			if ( (int) get_post_field( 'post_parent', $id ) !== $parent ) {
				$update['post_parent'] = $parent;
			}
			$content = $this->remap_ids( (string) get_post_field( 'post_content', $id, 'raw' ) );
			if ( get_post_field( 'post_content', $id, 'raw' ) !== $content ) {
				$update['post_content'] = $content;
			}
			if ( $update ) {
				$update['ID'] = $id;
				wp_update_post( wp_slash( $update ) );
			}
			if ( 'attachment' !== $p['type'] ) {
				$thumb = $p['thumbnail'] ? $this->resolve( $p['thumbnail'] ) : 0;
				if ( $thumb ) {
					set_post_thumbnail( $id, $thumb );
				} else {
					delete_post_thumbnail( $id );
				}
			}
		}

		/* translators: 1: created count, 2: updated count */
		$this->log[] = sprintf( __( 'Content: %1$d created, %2$d updated.', 'toypig-relocate' ), $created, $updated );
	}

	/**
	 * Saves one post.
	 *
	 * @param array $p        Payload.
	 * @param int   $existing Local id or 0.
	 * @return int Local id.
	 */
	private function save_post( array $p, $existing ) {
		$author = $p['author'] ? get_user_by( 'login', $p['author'] ) : false;
		$data   = array(
			'post_type'      => $p['type'],
			'post_name'      => $p['slug'],
			'post_status'    => $p['status'],
			'post_title'     => $this->replacer->replace( $p['title'] ),
			'post_content'   => $this->replacer->replace( $p['content'] ),
			'post_excerpt'   => $this->replacer->replace( $p['excerpt'] ),
			'post_date'      => $p['date'],
			'post_date_gmt'  => $p['date_gmt'],
			'menu_order'     => (int) $p['menu_order'],
			'comment_status' => $p['comment_status'],
			'ping_status'    => $p['ping_status'],
			'post_password'  => $p['password'],
			'post_mime_type' => $p['mime_type'],
			'post_author'    => $author ? $author->ID : get_current_user_id(),
		);
		if ( $existing ) {
			$data['ID'] = $existing;
			unset( $data['post_author'] ); // Keep the local author.
		}
		if ( 'attachment' === $p['type'] && ! empty( $p['meta']['_wp_attached_file'][0] ) ) {
			$uploads      = wp_get_upload_dir();
			$data['guid'] = trailingslashit( $uploads['baseurl'] ) . $p['meta']['_wp_attached_file'][0];
		}

		$id = $existing ? wp_update_post( wp_slash( $data ), true ) : wp_insert_post( wp_slash( $data ), true );
		if ( is_wp_error( $id ) ) {
			/* translators: 1: title, 2: error */
			$this->warnings[] = sprintf( __( 'Could not save "%1$s": %2$s', 'toypig-relocate' ), $p['title'], $id->get_error_message() );
			return 0;
		}

		update_post_meta( $id, Relocate_Changes::UID_META, $p['uid'] );

		foreach ( $p['meta'] as $key => $values ) {
			delete_post_meta( $id, $key );
			foreach ( (array) $values as $value ) {
				add_post_meta( $id, $key, wp_slash( $this->replacer->replace( $value ) ) );
			}
		}

		foreach ( $p['terms'] as $tax => $terms ) {
			if ( ! taxonomy_exists( $tax ) ) {
				continue;
			}
			$ids = array();
			foreach ( $terms as $t ) {
				$term = get_term_by( 'slug', $t['slug'], $tax );
				if ( ! $term ) {
					$args = array( 'slug' => $t['slug'] );
					if ( $t['parent'] ) {
						$parent = get_term_by( 'slug', $t['parent'], $tax );
						if ( $parent ) {
							$args['parent'] = $parent->term_id;
						}
					}
					$new = wp_insert_term( $t['name'], $tax, $args );
					if ( is_wp_error( $new ) ) {
						continue;
					}
					$ids[] = (int) $new['term_id'];
				} else {
					$ids[] = (int) $term->term_id;
				}
			}
			wp_set_object_terms( $id, $ids, $tax );
		}

		return (int) $id;
	}

	/**
	 * Rewrites post ids inside content to the local ids.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private function remap_ids( $content ) {
		$map = $this->map;
		if ( ! $map ) {
			return $content;
		}
		$content = preg_replace_callback(
			'/wp-image-(\d+)/',
			function ( $m ) use ( $map ) {
				return isset( $map[ (int) $m[1] ] ) ? 'wp-image-' . $map[ (int) $m[1] ] : $m[0];
			},
			$content
		);
		// Only inside block comments: <!-- wp:name {...} -->.
		return preg_replace_callback(
			'/<!--\s+wp:[a-z0-9\/-]+\s+\{.*?\}\s+\/?-->/s',
			function ( $block ) use ( $map ) {
				return preg_replace_callback(
					'/"(id|ref|mediaId)":(\d+)/',
					function ( $m ) use ( $map ) {
						return isset( $map[ (int) $m[2] ] ) ? '"' . $m[1] . '":' . $map[ (int) $m[2] ] : $m[0];
					},
					$block[0]
				);
			},
			$content
		);
	}

	/**
	 * Rebuilds menus and assigns their locations.
	 *
	 * @param array $menus Menu payloads.
	 */
	private function apply_menus( array $menus ) {
		foreach ( $menus as $m ) {
			$menu = wp_get_nav_menu_object( $m['slug'] );
			if ( ! $menu ) {
				$menu_id = wp_create_nav_menu( $m['name'] );
				if ( is_wp_error( $menu_id ) ) {
					$menu = wp_get_nav_menu_object( $m['name'] );
					if ( ! $menu ) {
						$this->warnings[] = $menu_id->get_error_message();
						continue;
					}
					$menu_id = $menu->term_id;
				}
			} else {
				$menu_id = $menu->term_id;
				wp_update_nav_menu_object( $menu_id, array( 'menu-name' => $m['name'] ) );
			}

			foreach ( (array) wp_get_nav_menu_items( $menu_id, array( 'post_status' => 'any' ) ) as $old ) {
				wp_delete_post( $old->ID, true );
			}

			$item_map = array();
			$skipped  = 0;
			foreach ( $m['items'] as $item ) {
				$args = array(
					'menu-item-title'       => $item['title'],
					'menu-item-type'        => $item['type'],
					'menu-item-object'      => $item['object'],
					'menu-item-position'    => $item['position'],
					'menu-item-target'      => $item['target'],
					'menu-item-attr-title'  => $item['attr_title'],
					'menu-item-description' => $item['description'],
					'menu-item-classes'     => $item['classes'],
					'menu-item-xfn'         => $item['xfn'],
					'menu-item-status'      => 'publish',
				);
				if ( 'post_type' === $item['type'] ) {
					$object_id = $this->resolve( $item['ref'] );
					if ( ! $object_id ) {
						++$skipped;
						continue;
					}
					$args['menu-item-object-id'] = $object_id;
				} elseif ( 'taxonomy' === $item['type'] ) {
					$term = $item['term'] ? get_term_by( 'slug', $item['term'], $item['object'] ) : false;
					if ( ! $term ) {
						++$skipped;
						continue;
					}
					$args['menu-item-object-id'] = $term->term_id;
				} else {
					$args['menu-item-url'] = $this->replacer->replace( $item['url'] );
				}
				$new_id = wp_update_nav_menu_item( $menu_id, 0, wp_slash( $args ) );
				if ( ! is_wp_error( $new_id ) ) {
					$item_map[ $item['source_id'] ] = $new_id;
				}
			}
			foreach ( $m['items'] as $item ) {
				if ( $item['parent'] && isset( $item_map[ $item['source_id'] ], $item_map[ $item['parent'] ] ) ) {
					update_post_meta( $item_map[ $item['source_id'] ], '_menu_item_menu_item_parent', (string) $item_map[ $item['parent'] ] );
				}
			}

			if ( $m['locations'] ) {
				$locations = (array) get_theme_mod( 'nav_menu_locations', array() );
				foreach ( $m['locations'] as $location ) {
					$locations[ $location ] = $menu_id;
				}
				set_theme_mod( 'nav_menu_locations', $locations );
			}

			/* translators: 1: menu name, 2: item count */
			$this->log[] = sprintf( __( 'Menu "%1$s": %2$d items.', 'toypig-relocate' ), $m['name'], count( $item_map ) );
			if ( $skipped ) {
				/* translators: 1: count, 2: menu name */
				$this->warnings[] = sprintf( __( '%1$d items in menu "%2$s" point at pages this site does not have yet; send those pages too.', 'toypig-relocate' ), $skipped, $m['name'] );
			}
		}
	}

	/**
	 * Applies settings groups.
	 *
	 * @param array $groups Groups.
	 * @param array $bundle Bundle.
	 */
	private function apply_options( array $groups, array $bundle ) {
		$allowed = Relocate_Changes::option_group_keys();
		foreach ( $groups as $group => $data ) {
			if ( ! is_string( $group ) || ! isset( $allowed[ $group ] ) || ! is_array( $data ) ) {
				/* translators: %s: settings group */
				$this->warnings[] = sprintf( __( 'Unknown settings group "%s" ignored.', 'toypig-relocate' ), sanitize_key( (string) $group ) );
				continue;
			}
			$values = isset( $data['values'] ) && is_array( $data['values'] ) ? $data['values'] : array();
			$refs   = isset( $data['refs'] ) && is_array( $data['refs'] ) ? $data['refs'] : array();
			// Only the options this group stands for; never any other option name from the bundle.
			$refs = array_intersect_key( $refs, array_flip( $allowed[ $group ]['refs'] ) );
			if ( 'customizer' === $group ) {
				// Theme mods only; these three point at local ids and are handled elsewhere.
				unset( $values['nav_menu_locations'], $values['custom_css_post_id'], $values['custom_logo'] );
			} else {
				$values = array_intersect_key( $values, array_flip( $allowed[ $group ]['values'] ) );
			}

			if ( 'customizer' === $group ) {
				if ( get_stylesheet() !== $bundle['stylesheet'] ) {
					/* translators: %s: theme folder */
					$this->warnings[] = sprintf( __( 'Customizer settings skipped: this site is not using the %s theme.', 'toypig-relocate' ), $bundle['stylesheet'] );
					continue;
				}
				foreach ( $values as $key => $value ) {
					set_theme_mod( $key, $this->replacer->replace( $value ) );
				}
				if ( array_key_exists( 'custom_logo', $refs ) ) {
					$logo = $this->resolve( $refs['custom_logo'] );
					$logo ? set_theme_mod( 'custom_logo', $logo ) : remove_theme_mod( 'custom_logo' );
				}
			} else {
				foreach ( $values as $key => $value ) {
					update_option( $key, $this->replacer->replace( $value ) );
				}
				foreach ( $refs as $key => $ref ) {
					$local = $ref ? $this->resolve( $ref ) : 0;
					if ( $ref && ! $local ) {
						/* translators: 1: setting, 2: page slug */
						$this->warnings[] = sprintf( __( '%1$s not changed: this site has no "%2$s" yet; send that page too.', 'toypig-relocate' ), $key, $ref['slug'] );
						continue;
					}
					update_option( $key, $local );
				}
			}
			$labels = Relocate_Changes::option_groups();
			/* translators: %s: settings group */
			$this->log[] = sprintf( __( 'Settings: %s.', 'toypig-relocate' ), isset( $labels[ $group ] ) ? $labels[ $group ] : $group );
		}
	}
}
