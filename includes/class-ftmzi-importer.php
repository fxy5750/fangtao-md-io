<?php
/**
 * ZIP archive importer.
 *
 * @package Fangtao_MD_IO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class FTMZI_Importer {

	const FALLBACK_UPLOAD_SIZE             = 209715200;
	const DEFAULT_ARCHIVE_ENTRIES          = 500;
	const DOCUMENT_EXTENSIONS              = array( 'md', 'markdown', 'mdown', 'mkdn', 'mkd', 'mdwn', 'mdtxt', 'mdtext', '文本', 'txt' );
	const ALLOWED_ASSET_EXTENSIONS_OPTION  = 'ftmzi_allowed_asset_extensions';
	const MAX_ARCHIVE_SIZE_OPTION          = 'ftmzi_max_archive_size_mb';
	const MAX_EXTRACTED_SIZE_OPTION        = 'ftmzi_max_extracted_size_mb';
	const MAX_MARKDOWN_SIZE_OPTION         = 'ftmzi_max_markdown_size_mb';
	const MAX_ASSET_SIZE_OPTION            = 'ftmzi_max_asset_size_mb';
	const MAX_ARCHIVE_ENTRIES_OPTION       = 'ftmzi_max_archive_entries';
	const IGNORE_XMP_METADATA_OPTION       = 'ftmzi_ignore_xmp_metadata';
	private const IMPORT_STATE_META        = '_ftmzi_import_state';

	/**
	 * Markdown helper.
	 *
	 * @var FTMZI_Markdown
	 */
	private $markdown;

	/**
	 * Imported media cache.
	 *
	 * @var array<string, array{id: int, url: string}>
	 */
	private $media_cache = array();
	private $document_assets = array();
	private $previous_assets = array();
	private $legacy_assets = array();
	private $missing_images = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->markdown = new FTMZI_Markdown();
	}

	/**
	 * Return safe asset extensions grouped for the settings screen.
	 *
	 * @return array<string, array<int, string>>
	 */
	public static function get_asset_groups() {
		return array(
			'image'    => array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' ),
			'video'    => array( 'mp4', 'm4v', 'mov', 'wmv', 'avi', 'mpg', 'mpeg', 'webm', 'ogv', '3gp', '3g2' ),
			'audio'    => array( 'mp3', 'm4a', 'ogg', 'wav' ),
			'document' => array( 'pdf' ),
		);
	}

	/**
	 * Return every asset extension supported by the importer.
	 *
	 * @return array<int, string>
	 */
	public static function get_supported_asset_extensions() {
		$extensions = array();

		foreach ( self::get_asset_groups() as $group ) {
			$extensions = array_merge( $extensions, $group );
		}

		return array_values( array_unique( $extensions ) );
	}

	/**
	 * Sanitize a selected asset-extension list.
	 *
	 * @param mixed $extensions Submitted extensions.
	 * @return array<int, string>
	 */
	public static function sanitize_asset_extensions( $extensions ) {
		$extensions = is_array( $extensions ) ? $extensions : array();
		$extensions = array_map( 'sanitize_key', $extensions );

		return array_values( array_intersect( self::get_supported_asset_extensions(), $extensions ) );
	}

	/**
	 * Return configured ZIP asset extensions.
	 *
	 * @return array<int, string>
	 */
	public static function get_allowed_asset_extensions() {
		$stored = get_option( self::ALLOWED_ASSET_EXTENSIONS_OPTION, null );

		if ( null === $stored ) {
			return self::get_supported_asset_extensions();
		}

		return self::sanitize_asset_extensions( $stored );
	}

	/**
	 * Resolve the effective import limits in bytes and entries.
	 *
	 * A zero or empty size option follows the effective PHP/WordPress upload
	 * limit. Actual bytes are still checked during extraction.
	 *
	 * @return array<string, int>
	 */
	public static function get_limits() {
		$php_limit = (int) wp_max_upload_size();

		if ( $php_limit <= 0 ) {
			$php_limit = self::FALLBACK_UPLOAD_SIZE;
		}

		$entries = absint( get_option( self::MAX_ARCHIVE_ENTRIES_OPTION, 0 ) );

		return array(
			'php_upload_size' => $php_limit,
			'archive_size'    => self::size_option( self::MAX_ARCHIVE_SIZE_OPTION, $php_limit ),
			'extracted_size'  => self::size_option( self::MAX_EXTRACTED_SIZE_OPTION, $php_limit ),
			'markdown_size'   => self::size_option( self::MAX_MARKDOWN_SIZE_OPTION, $php_limit ),
			'asset_size'      => self::size_option( self::MAX_ASSET_SIZE_OPTION, $php_limit ),
			'archive_entries' => $entries ? min( $entries, 10000 ) : self::DEFAULT_ARCHIVE_ENTRIES,
		);
	}

	/**
	 * Convert a configured megabyte value to bytes.
	 *
	 * @param string $option_name Option key.
	 * @param int    $fallback    Default byte limit.
	 * @return int
	 */
	private static function size_option( $option_name, $fallback ) {
		$megabytes = absint( get_option( $option_name, 0 ) );

		if ( ! $megabytes ) {
			return $fallback;
		}

		$max_megabytes = min( 102400, (int) floor( PHP_INT_MAX / MB_IN_BYTES ) );

		return min( $megabytes, $max_megabytes ) * MB_IN_BYTES;
	}

	/**
	 * Import an uploaded Markdown file or ZIP archive.
	 *
	 * @param array  $upload      Uploaded file data.
	 * @param string $post_type   Destination post type.
	 * @param string $post_status Destination post status.
	 * @param int    $category_id Destination category ID for posts.
	 * @param bool   $import_remote_images Whether remote HTTP images should be imported.
	 * @param string $markdown_parser Markdown parser key.
	 * @param string $post_date Optional site-local post date.
	 * @param string $post_password Optional post password.
	 * @param bool   $incremental Update matched imports instead of creating duplicates.
	 * @return array|WP_Error
	 */
	public function import( $upload, $post_type, $post_status, $category_id = 0, $import_remote_images = false, $markdown_parser = FTMZI_Markdown::DEFAULT_PARSER, $post_date = '', $post_password = '', $incremental = false ) {
		$this->media_cache = array();
		$this->missing_images = array();

		if ( $incremental && ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return new WP_Error( 'ftmzi_incremental_wordpress_version', __( 'Incremental import requires WordPress 6.2 or later.', 'fangtao-md-io' ) );
		}

		$extension         = $this->validate_upload( $upload );
		$markdown_parser   = FTMZI_Markdown::sanitize_parser( $markdown_parser );

		if ( is_wp_error( $extension ) ) {
			return $extension;
		}

		if ( 'zip' !== $extension ) {
			$markdown_path = sanitize_file_name( basename( $upload['name'] ) );
			$archive       = array(
				'files'    => array(
					$markdown_path => $upload['tmp_name'],
				),
				'markdown' => array( $markdown_path ),
				'dates'    => array(),
			);

			return $this->import_documents( $archive, $post_type, $post_status, $category_id, $import_remote_images, $markdown_parser, $post_date, $post_password, $incremental );
		}

		$temp_dir = trailingslashit( get_temp_dir() ) . 'ftmzi-' . wp_generate_uuid4();

		if ( ! wp_mkdir_p( $temp_dir ) ) {
			return new WP_Error(
				'ftmzi_temp_directory',
				__( 'Could not create a temporary extraction directory. Check PHP temporary directory permissions.', 'fangtao-md-io' )
			);
		}

		try {
			$archive = $this->extract_archive( $upload['tmp_name'], $temp_dir );

			if ( is_wp_error( $archive ) ) {
				return $archive;
			}

			return $this->import_documents( $archive, $post_type, $post_status, $category_id, $import_remote_images, $markdown_parser, $post_date, $post_password, $incremental );
		} finally {
			$this->remove_directory( $temp_dir );
		}
	}

	/**
	 * Import all Markdown documents from a prepared file map.
	 *
	 * @param array  $archive     Prepared file map, Markdown paths, and optional ZIP dates.
	 * @param string $post_type   Destination post type.
	 * @param string $post_status Destination post status.
	 * @param int    $category_id Destination category ID for posts.
	 * @param bool   $import_remote_images Whether remote HTTP images should be imported.
	 * @param string $markdown_parser Markdown parser key.
	 * @param string $post_date Optional site-local post date.
	 * @param string $post_password Optional post password.
	 * @param bool   $incremental Update matched imports instead of creating duplicates.
	 * @return array
	 */
	private function import_documents( $archive, $post_type, $post_status, $category_id, $import_remote_images, $markdown_parser, $post_date, $post_password, $incremental ) {
		$results = array(
			'created'  => array(),
			'failed'   => array(),
			'warnings' => array(),
		);

		foreach ( $archive['markdown'] as $markdown_path ) {
			$file_date = isset( $archive['dates'][ $markdown_path ] ) ? (int) $archive['dates'][ $markdown_path ] : 0;

			$document = $this->import_document(
				$markdown_path,
				$archive['files'],
				$post_type,
				$post_status,
				$category_id,
				$import_remote_images,
				$markdown_parser,
				$post_date,
				$post_password,
				$file_date,
				$incremental
			);

			if ( is_wp_error( $document ) ) {
				$results['failed'][] = array(
					'file'    => $markdown_path,
					'message' => $document->get_error_message(),
				);
				continue;
			}

			$results['created'][] = $document;

			foreach ( $document['warnings'] as $warning ) {
				$results['warnings'][] = sprintf(
					/* translators: 1: Markdown filename, 2: warning. */
					__( '%1$s: %2$s', 'fangtao-md-io' ),
					$markdown_path,
					$warning
				);
			}
		}

		return $results;
	}

	/**
	 * Validate uploaded file metadata.
	 *
	 * @param array $upload Uploaded file data.
	 * @return string|WP_Error
	 */
	private function validate_upload( $upload ) {
		if ( empty( $upload['tmp_name'] ) || ! isset( $upload['error'], $upload['size'], $upload['name'] ) ) {
			return new WP_Error(
				'ftmzi_missing_upload',
				__( 'Please choose a Markdown or ZIP file.', 'fangtao-md-io' )
			);
		}

		if ( UPLOAD_ERR_OK !== (int) $upload['error'] ) {
			return new WP_Error(
				'ftmzi_upload_error',
				sprintf(
					/* translators: %d: PHP upload error code. */
					__( 'File upload failed with error code: %d.', 'fangtao-md-io' ),
					(int) $upload['error']
				)
			);
		}

		$extension = strtolower( pathinfo( sanitize_file_name( $upload['name'] ), PATHINFO_EXTENSION ) );

		if ( 'zip' !== $extension && ! in_array( $extension, self::DOCUMENT_EXTENSIONS, true ) ) {
			return new WP_Error(
				'ftmzi_upload_extension',
				__( 'Only Markdown text files and .zip files are supported.', 'fangtao-md-io' )
			);
		}

		$limits      = self::get_limits();
		$actual_size = is_file( $upload['tmp_name'] ) ? filesize( $upload['tmp_name'] ) : false;
		$size_limit  = 'zip' === $extension ? $limits['archive_size'] : $limits['markdown_size'];

		if ( false === $actual_size || $actual_size > $size_limit ) {
			return new WP_Error(
				'ftmzi_upload_size',
				'zip' === $extension
					/* translators: %s: maximum ZIP file size. */
					? sprintf( __( 'ZIP files cannot exceed %s.', 'fangtao-md-io' ), size_format( $size_limit ) )
					/* translators: %s: maximum Markdown file size. */
					: sprintf( __( 'Markdown files cannot exceed %s.', 'fangtao-md-io' ), size_format( $size_limit ) )
			);
		}

		return $extension;
	}

	/**
	 * Safely extract supported archive entries.
	 *
	 * @param string $zip_path ZIP file path.
	 * @param string $temp_dir Temporary extraction directory.
	 * @return array|WP_Error
	 */
	private function extract_archive( $zip_path, $temp_dir ) {
		if ( class_exists( 'ZipArchive' ) ) {
			return $this->extract_archive_ziparchive( $zip_path, $temp_dir );
		}

		return $this->extract_archive_wordpress( $zip_path, $temp_dir );
	}

	/**
	 * Extract supported entries with the PHP ZIP extension.
	 *
	 * @param string $zip_path ZIP file path.
	 * @param string $temp_dir Temporary extraction directory.
	 * @return array|WP_Error
	 */
	private function extract_archive_ziparchive( $zip_path, $temp_dir ) {
		$limits = self::get_limits();
		$zip  = new ZipArchive();
		$open = $zip->open( $zip_path );

		if ( true !== $open ) {
			return new WP_Error(
				'ftmzi_invalid_archive',
				__( 'Could not open the ZIP file. It may be damaged or invalid.', 'fangtao-md-io' )
			);
		}

		if ( $zip->numFiles > $limits['archive_entries'] ) {
			$zip->close();

			return new WP_Error(
				'ftmzi_archive_entries',
				/* translators: %d: maximum ZIP entry count. */
				sprintf( __( 'The ZIP cannot contain more than %d files.', 'fangtao-md-io' ), $limits['archive_entries'] )
			);
		}

		$files          = array();
		$markdown_files = array();
		$markdown_dates = array();
		$total_size     = 0;
		$actual_total   = 0;
		$allowed_assets = self::get_allowed_asset_extensions();
		$allowed_docs   = self::DOCUMENT_EXTENSIONS;

		for ( $index = 0; $index < $zip->numFiles; $index++ ) {
			$stat = $zip->statIndex( $index );

			if ( false === $stat || empty( $stat['name'] ) ) {
				continue;
			}

			$original_path = str_replace( '\\', '/', $stat['name'] );

			if ( '/' === substr( $original_path, -1 ) || 0 === strpos( $original_path, '__MACOSX/' ) ) {
				continue;
			}

			$archive_path = $this->normalize_archive_path( $original_path );

			if ( false === $archive_path || $archive_path !== ltrim( $original_path, './' ) ) {
				$zip->close();

				return new WP_Error(
					'ftmzi_unsafe_path',
					__( 'The ZIP contains an unsafe file path. Import stopped.', 'fangtao-md-io' )
				);
			}

			if ( $this->is_zip_symlink( $zip, $index ) ) {
				$zip->close();

				return new WP_Error(
					'ftmzi_archive_symlink',
					__( 'The ZIP contains a symbolic link. Import stopped.', 'fangtao-md-io' )
				);
			}

			$extension = strtolower( pathinfo( $archive_path, PATHINFO_EXTENSION ) );

			if ( ! in_array( $extension, array_merge( $allowed_docs, $allowed_assets ), true ) ) {
				continue;
			}

			$file_size = isset( $stat['size'] ) ? (int) $stat['size'] : 0;
			$size_limit = in_array( $extension, $allowed_docs, true ) ? $limits['markdown_size'] : $limits['asset_size'];

			if ( $file_size > $size_limit ) {
				$zip->close();

				return new WP_Error(
					'ftmzi_entry_size',
					sprintf(
						/* translators: %s: archive path. */
						__( 'File is too large to import: %s', 'fangtao-md-io' ),
						$archive_path
					)
				);
			}

			$total_size += $file_size;

			if ( $total_size > $limits['extracted_size'] ) {
				$zip->close();

				return new WP_Error(
					'ftmzi_extracted_size',
					/* translators: %s: maximum combined extracted size. */
					sprintf( __( 'The total extracted ZIP content cannot exceed %s.', 'fangtao-md-io' ), size_format( $limits['extracted_size'] ) )
				);
			}

			$destination = trailingslashit( $temp_dir ) . str_replace( '/', DIRECTORY_SEPARATOR, $archive_path );

			if ( ! wp_mkdir_p( dirname( $destination ) ) ) {
				$zip->close();

				return new WP_Error(
					'ftmzi_extract_directory',
					__( 'Could not create a ZIP subdirectory.', 'fangtao-md-io' )
				);
			}

			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- WP_Filesystem does not expose streams for extraction with a byte limit.
			$source_stream      = $zip->getStream( $stat['name'] );
			$destination_stream = fopen( $destination, 'wb' );

			if ( false === $source_stream || false === $destination_stream ) {
				if ( is_resource( $source_stream ) ) {
					fclose( $source_stream );
				}
				if ( is_resource( $destination_stream ) ) {
					fclose( $destination_stream );
				}

				$zip->close();

				return new WP_Error(
					'ftmzi_extract_file',
					sprintf(
						/* translators: %s: archive path. */
						__( 'Could not extract file: %s', 'fangtao-md-io' ),
						$archive_path
					)
				);
			}

			$copied_size = stream_copy_to_stream( $source_stream, $destination_stream, $size_limit + 1 );
			fclose( $source_stream );
			fclose( $destination_stream );
			// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			if ( false === $copied_size || $copied_size > $size_limit ) {
				wp_delete_file( $destination );
				$zip->close();

				return new WP_Error(
					'ftmzi_entry_size',
					sprintf(
						/* translators: %s: archive path. */
						__( 'File is too large to import: %s', 'fangtao-md-io' ),
						$archive_path
					)
				);
			}

			$actual_total += $copied_size;

			if ( $actual_total > $limits['extracted_size'] ) {
				wp_delete_file( $destination );
				$zip->close();

				return new WP_Error(
					'ftmzi_extracted_size',
					/* translators: %s: maximum combined extracted size. */
					sprintf( __( 'The total extracted ZIP content cannot exceed %s.', 'fangtao-md-io' ), size_format( $limits['extracted_size'] ) )
				);
			}

			$files[ $archive_path ] = $destination;

			if ( in_array( $extension, $allowed_docs, true ) ) {
				$markdown_files[] = $archive_path;

				if ( ! empty( $stat['mtime'] ) ) {
					$markdown_dates[ $archive_path ] = (int) $stat['mtime'];
				}
			}
		}

		$zip->close();
		natcasesort( $markdown_files );

		if ( empty( $markdown_files ) ) {
			return new WP_Error(
				'ftmzi_no_markdown',
				__( 'No supported Markdown text file was found in the ZIP.', 'fangtao-md-io' )
			);
		}

		return array(
			'files'    => $files,
			'markdown' => array_values( $markdown_files ),
			'dates'    => $markdown_dates,
		);
	}

	/**
	 * Extract an archive through WordPress and its bundled PclZip fallback.
	 *
	 * @param string $zip_path ZIP file path.
	 * @param string $temp_dir Temporary extraction directory.
	 * @return array|WP_Error
	 */
	private function extract_archive_wordpress( $zip_path, $temp_dir ) {
		$limits = self::get_limits();
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';

		$zip     = new PclZip( $zip_path );
		$entries = $zip->listContent();

		if ( ! is_array( $entries ) || empty( $entries ) ) {
			return new WP_Error(
				'ftmzi_invalid_archive',
				__( 'Could not open the ZIP file. It may be damaged or invalid.', 'fangtao-md-io' )
			);
		}

		if ( count( $entries ) > $limits['archive_entries'] ) {
			return new WP_Error(
				'ftmzi_archive_entries',
				/* translators: %d: maximum ZIP entry count. */
				sprintf( __( 'The ZIP cannot contain more than %d files.', 'fangtao-md-io' ), $limits['archive_entries'] )
			);
		}

		$expected_files = array();
		$selected_files = array();
		$markdown_files = array();
		$markdown_dates = array();
		$total_size     = 0;
		$allowed_assets = self::get_allowed_asset_extensions();
		$allowed_docs   = self::DOCUMENT_EXTENSIONS;

		foreach ( $entries as $entry ) {
			if ( empty( $entry['filename'] ) || ! empty( $entry['folder'] ) ) {
				continue;
			}

			$original_path = str_replace( '\\', '/', $entry['filename'] );

			if ( 0 === strpos( $original_path, '__MACOSX/' ) ) {
				continue;
			}

			$archive_path = $this->normalize_archive_path( $original_path );

			if ( false === $archive_path || $archive_path !== ltrim( $original_path, './' ) ) {
				return new WP_Error(
					'ftmzi_unsafe_path',
					__( 'The ZIP contains an unsafe file path. Import stopped.', 'fangtao-md-io' )
				);
			}

			if (
				isset( $entry['external'] ) &&
				0120000 === ( ( (int) $entry['external'] >> 16 ) & 0170000 )
			) {
				return new WP_Error(
					'ftmzi_archive_symlink',
					__( 'The ZIP contains a symbolic link. Import stopped.', 'fangtao-md-io' )
				);
			}

			$extension = strtolower( pathinfo( $archive_path, PATHINFO_EXTENSION ) );

			if ( ! in_array( $extension, array_merge( $allowed_docs, $allowed_assets ), true ) ) {
				continue;
			}

			$file_size  = isset( $entry['size'] ) ? (int) $entry['size'] : 0;
			$size_limit = in_array( $extension, $allowed_docs, true ) ? $limits['markdown_size'] : $limits['asset_size'];

			if ( $file_size > $size_limit ) {
				return new WP_Error(
					'ftmzi_entry_size',
					sprintf(
						/* translators: %s: archive path. */
						__( 'File is too large to import: %s', 'fangtao-md-io' ),
						$archive_path
					)
				);
			}

			$total_size += $file_size;

			if ( $total_size > $limits['extracted_size'] ) {
				return new WP_Error(
					'ftmzi_extracted_size',
					/* translators: %s: maximum combined extracted size. */
					sprintf( __( 'The total extracted ZIP content cannot exceed %s.', 'fangtao-md-io' ), size_format( $limits['extracted_size'] ) )
				);
			}

			$expected_files[ $archive_path ] = trailingslashit( $temp_dir ) . str_replace( '/', DIRECTORY_SEPARATOR, $archive_path );
			$selected_files[] = $entry['filename'];

			if ( in_array( $extension, $allowed_docs, true ) ) {
				$markdown_files[] = $archive_path;

				if ( ! empty( $entry['mtime'] ) ) {
					$markdown_dates[ $archive_path ] = (int) $entry['mtime'];
				}
			}
		}

		if ( empty( $markdown_files ) ) {
			return new WP_Error(
				'ftmzi_no_markdown',
				__( 'No supported Markdown text file was found in the ZIP.', 'fangtao-md-io' )
			);
		}

		$unzipped = $zip->extract(
			PCLZIP_OPT_PATH,
			$temp_dir,
			PCLZIP_OPT_BY_NAME,
			array_values( array_unique( $selected_files ) )
		);

		if ( 0 === $unzipped || ! is_array( $unzipped ) ) {
			return new WP_Error(
				'ftmzi_extract_file',
				sprintf(
					/* translators: %s: PclZip error. */
					__( 'WordPress could not extract the ZIP: %s', 'fangtao-md-io' ),
					$zip->errorInfo( true )
				)
			);
		}

		$actual_total = 0;

		foreach ( $expected_files as $archive_path => $destination ) {
			if ( is_link( $destination ) || ! is_readable( $destination ) ) {
				return new WP_Error(
					'ftmzi_extract_file',
					sprintf(
						/* translators: %s: archive path. */
						__( 'Could not extract file: %s', 'fangtao-md-io' ),
						$archive_path
					)
				);
			}

			$extension   = strtolower( pathinfo( $archive_path, PATHINFO_EXTENSION ) );
			$size_limit  = in_array( $extension, $allowed_docs, true ) ? $limits['markdown_size'] : $limits['asset_size'];
			$actual_size = filesize( $destination );

			if ( false === $actual_size || $actual_size > $size_limit ) {
				return new WP_Error(
					'ftmzi_entry_size',
					sprintf(
						/* translators: %s: archive path. */
						__( 'File is too large to import: %s', 'fangtao-md-io' ),
						$archive_path
					)
				);
			}

			$actual_total += $actual_size;

			if ( $actual_total > $limits['extracted_size'] ) {
				return new WP_Error(
					'ftmzi_extracted_size',
					/* translators: %s: maximum combined extracted size. */
					sprintf( __( 'The total extracted ZIP content cannot exceed %s.', 'fangtao-md-io' ), size_format( $limits['extracted_size'] ) )
				);
			}
		}

		natcasesort( $markdown_files );

		return array(
			'files'    => $expected_files,
			'markdown' => array_values( $markdown_files ),
			'dates'    => $markdown_dates,
		);
	}

	/**
	 * Import one Markdown document.
	 *
	 * @param string $markdown_path Archive-relative Markdown path.
	 * @param array  $files         Extracted file map.
	 * @param string $post_type     Destination post type.
	 * @param string $post_status   Destination post status.
	 * @param int    $category_id   Destination category ID for posts.
	 * @param bool   $import_remote_images Whether remote HTTP images should be imported.
	 * @param string $markdown_parser Markdown parser key.
	 * @param string $post_date Optional site-local post date.
	 * @param string $post_password Optional post password.
	 * @param int    $file_date     Optional ZIP entry modification timestamp.
	 * @param bool   $incremental   Update matched imports instead of creating duplicates.
	 * @return array|WP_Error
	 */
	private function import_document( $markdown_path, $files, $post_type, $post_status, $category_id, $import_remote_images, $markdown_parser, $post_date, $post_password, $file_date, $incremental ) {
		if ( empty( $files[ $markdown_path ] ) || ! is_readable( $files[ $markdown_path ] ) ) {
			return new WP_Error(
				'ftmzi_read_markdown',
				__( 'Could not read the Markdown file.', 'fangtao-md-io' )
			);
		}

		$source = file_get_contents( $files[ $markdown_path ] );

		if ( false === $source ) {
			return new WP_Error(
				'ftmzi_read_markdown',
				__( 'Could not read the Markdown file.', 'fangtao-md-io' )
			);
		}

		$front_matter = $this->markdown->extract_front_matter( $source );
		$heading      = $this->markdown->extract_first_heading( $front_matter['content'] );
		$meta         = $front_matter['meta'];
		$title        = ! empty( $meta['title'] ) ? $meta['title'] : $heading['title'];
		$title        = $title ? $title : pathinfo( basename( $markdown_path ), PATHINFO_FILENAME );
		$title        = sanitize_text_field( $this->decode_title_entities( $title ) );
		$excerpt      = '';

		if ( ! empty( $meta['excerpt'] ) ) {
			$excerpt = $meta['excerpt'];
		} elseif ( ! empty( $meta['description'] ) ) {
			$excerpt = $meta['description'];
		}

		$slug = '';
		if ( ! empty( $meta['slug'] ) ) {
			$slug = sanitize_title( $meta['slug'] );
		} elseif ( ! empty( $meta['permalink'] ) ) {
			$permalink_path = wp_parse_url( $meta['permalink'], PHP_URL_PATH );
			$slug = sanitize_title( rawurldecode( basename( untrailingslashit( (string) $permalink_path ) ) ) );
		}

		$this->document_assets = array();
		$this->previous_assets = array();
		$this->legacy_assets   = array();
		$source_time           = $this->source_modified_time( $meta, $file_date );
		$existing              = $incremental ? $this->find_imported_post( $post_type, $slug, $markdown_path, $title ) : null;

		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		if ( $existing ) {
			if ( ! current_user_can( 'edit_post', $existing->ID ) ) {
				return new WP_Error( 'ftmzi_incremental_permission', __( 'You cannot edit the matching content item.', 'fangtao-md-io' ) );
			}

			$state                 = get_post_meta( $existing->ID, self::IMPORT_STATE_META, true );
			$this->previous_assets = $state['assets'] ?? array();
			$latest_time           = (int) ( $state['time'] ?? get_post_timestamp( $existing, 'date' ) );

			if ( ( $state['fingerprint'] ?? '' ) !== $this->content_fingerprint( $existing ) ) {
				$latest_time = max( $latest_time, (int) get_post_timestamp( $existing, 'modified' ) );
			}

			if ( $source_time <= $latest_time ) {
				return $this->repair_existing_images( $existing, $markdown_path, $files, $latest_time );
			}

			if ( ! $this->previous_assets ) {
				$this->legacy_assets = $this->legacy_attachment_index( $existing->ID );
			}
		}

		$warnings         = array();
		$effective_status = $this->front_matter_status( $meta, $post_type, $post_status );
		$post_data        = array(
			'post_type'    => $post_type,
			'post_status'  => $effective_status,
			'post_title'   => $title,
			'post_excerpt' => sanitize_textarea_field( $excerpt ),
			'post_content' => '',
		);

		if ( 'post' === $post_type && $category_id ) {
			$post_data['post_category'] = array( $category_id );
		}

		if ( $slug ) {
			$post_data['post_name'] = $slug;
		}

		if ( $post_date ) {
			$post_data['post_date']     = $post_date;
			$post_data['post_date_gmt'] = get_gmt_from_date( $post_date );
		} elseif ( $file_date > 0 ) {
			$post_data['post_date']     = wp_date( 'Y-m-d H:i:s', $file_date );
			$post_data['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $file_date );
		} elseif ( ! empty( $meta['date'] ) ) {
			$date = date_create( $meta['date'], wp_timezone() );

			if ( false !== $date ) {
				$date->setTimezone( wp_timezone() );
				$post_data['post_date']     = $date->format( 'Y-m-d H:i:s' );
				$post_data['post_date_gmt'] = get_gmt_from_date( $post_data['post_date'] );
			} else {
				$warnings[] = __( 'The Front Matter date could not be recognized. The current time was used.', 'fangtao-md-io' );
			}
		}

		if ( ! empty( $meta['password'] ) ) {
			$post_data['post_password'] = substr( sanitize_text_field( $meta['password'] ), 0, 255 );
		} elseif ( $post_password ) {
			$post_data['post_password'] = substr( sanitize_text_field( $post_password ), 0, 255 );
		}

		$post_id = $existing ? $existing->ID : wp_insert_post( wp_slash( $post_data ), true );

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$first_attachment_id = 0;
		$markdown_content    = $this->replace_image_references(
			$heading['content'],
			$markdown_path,
			$files,
			$post_id,
			$warnings,
			$first_attachment_id,
			$import_remote_images
		);

		if ( is_wp_error( $markdown_content ) ) {
			if ( ! $existing ) {
				$this->delete_failed_import( $post_id );
			}
			return $markdown_content;
		}

		$markdown_content    = $this->replace_asset_references(
			$markdown_content,
			$markdown_path,
			$files,
			$post_id,
			$warnings
		);
		$html                = $this->markdown->convert( $markdown_content, $markdown_parser );

		if ( is_wp_error( $html ) ) {
			if ( ! $existing ) {
				$this->delete_failed_import( $post_id );
			}
			return $html;
		}

		$changes = array( 'post_content' => $html );
		if ( $existing ) {
			$changes['post_title'] = $post_data['post_title'];
			if ( isset( $meta['excerpt'] ) || isset( $meta['description'] ) ) {
				$changes['post_excerpt'] = $post_data['post_excerpt'];
			}
			$changes = array_filter(
				$changes,
				static function ( $value, $field ) use ( $existing ) {
					return $value !== $existing->$field;
				},
				ARRAY_FILTER_USE_BOTH
			);

			if ( ! $this->can_apply_update( $existing ) ) {
				return new WP_Error( 'ftmzi_incremental_conflict', __( 'The matching content item changed during import. Import it again to recheck.', 'fangtao-md-io' ) );
			}
		}

		if ( $changes ) {
			$changes['ID'] = $post_id;
			if ( $existing ) {
				$changes['edit_date'] = true;
			}
			$updated = wp_update_post( wp_slash( $changes ), true );
			if ( is_wp_error( $updated ) ) {
				if ( ! $existing ) {
					$this->delete_failed_import( $post_id );
				}
				return $updated;
			}
		}

		if ( ! $existing ) {
			$this->apply_front_matter_terms( $post_id, $post_type, $meta, $warnings );
		}

		$featured_reference     = '';
		$featured_attachment_id = ! empty( $meta['featured_image_id'] ) ? absint( $meta['featured_image_id'] ) : 0;
		$explicit_featured      = false;

		foreach ( array( 'featured_image', 'cover', 'image' ) as $featured_key ) {
			if ( ! empty( $meta[ $featured_key ] ) ) {
				$featured_reference = $meta[ $featured_key ];
				break;
			}
		}

		if ( ! $featured_attachment_id && ctype_digit( (string) $featured_reference ) ) {
			$featured_attachment_id = absint( $featured_reference );
		}

		if ( $featured_attachment_id && wp_attachment_is_image( $featured_attachment_id ) ) {
			$first_attachment_id = $featured_attachment_id;
			$explicit_featured   = true;
		} elseif ( $featured_reference ) {
			$existing_attachment_id = $this->is_remote_http_reference( $featured_reference )
				? attachment_url_to_postid( esc_url_raw( $featured_reference ) )
				: 0;
			$featured = $existing_attachment_id
				? array( 'id' => $existing_attachment_id, 'url' => wp_get_attachment_url( $existing_attachment_id ) )
				: ( $this->is_remote_http_reference( $featured_reference )
					? ( $import_remote_images ? $this->import_remote_image_reference( $featured_reference, $post_id, '' ) : new WP_Error( 'ftmzi_remote_image_disabled', __( 'The featured image is remote, but remote image importing is not enabled.', 'fangtao-md-io' ) ) )
					: $this->import_image_reference( $featured_reference, $markdown_path, $files, $post_id, '' ) );

			if ( is_wp_error( $featured ) ) {
				$warnings[] = $featured->get_error_message();
			} else {
				$first_attachment_id = $featured['id'];
				$explicit_featured   = true;
			}
		}

		$previous_cover = $existing ? (int) get_post_thumbnail_id( $post_id ) : 0;
		if ( $previous_cover && ! $explicit_featured ) {
			// Keep an existing cover unless this import replaced the same archive asset.
			$first_attachment_id = $previous_cover;
			foreach ( $this->document_assets as $asset_path => $asset ) {
				$previous = $this->previous_asset( $asset_path );
				if ( $previous_cover === (int) ( $previous['id'] ?? 0 ) ) {
					$first_attachment_id = $asset['id'];
					break;
				}
			}
		}

		$cover_changed = false;
		if ( $first_attachment_id && $first_attachment_id !== $previous_cover && post_type_supports( $post_type, 'thumbnail' ) ) {
			$cover_changed = (bool) set_post_thumbnail( $post_id, $first_attachment_id );
		}

		update_post_meta( $post_id, '_ftmzi_source_file', sanitize_text_field( $markdown_path ) );
		$this->save_import_state( $post_id, $source_time, $this->document_assets );

		return array(
			'id'        => $post_id,
			'title'     => get_the_title( $post_id ),
			'file'      => $markdown_path,
			'operation' => $existing ? ( $changes || $cover_changed ? 'updated' : 'unchanged' ) : 'created',
			'warnings'  => $warnings,
		);
	}

	private function find_imported_post( $post_type, $slug, $markdown_path, $title ) {
		$query = array(
			'post_type'   => $post_type,
			'post_status' => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'numberposts' => 2,
			'meta_key'    => '_ftmzi_source_file',
		);
		$matches = $slug ? get_posts( $query + array( 'name' => $slug ) ) : array();

		if ( ! $matches ) {
			$matches = get_posts( $query + array( 'meta_value' => sanitize_text_field( $markdown_path ), 'title' => $title ) );
		}

		if ( count( $matches ) > 1 ) {
			return new WP_Error( 'ftmzi_incremental_ambiguous', __( 'More than one imported item matches. Set an explicit slug in the Markdown file before updating.', 'fangtao-md-io' ) );
		}

		return $matches[0] ?? null;
	}

	private function source_modified_time( $meta, $file_date ) {
		$value = $meta['modified'] ?? '';
		if ( '' === $value ) {
			if ( $file_date > 0 ) {
				return $file_date;
			}
			$value = $meta['date'] ?? '';
		}

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:?\d{2})?)?$/D', $value ) ) {
			return 0;
		}

		$date   = date_create_immutable( $value, wp_timezone() );
		$errors = date_get_last_errors();
		return $date && empty( $errors['warning_count'] ) && empty( $errors['error_count'] ) ? $date->getTimestamp() : 0;
	}

	private function save_import_state( $post_id, $source_time, $assets ) {
		$post = get_post( $post_id );
		update_post_meta(
			$post_id,
			self::IMPORT_STATE_META,
			wp_slash(
				array(
					'time'        => $source_time > 0 ? $source_time : (int) get_post_timestamp( $post, 'modified' ),
					'fingerprint' => $this->content_fingerprint( $post ),
					'assets'      => $assets,
				)
			)
		);
	}

	private function content_fingerprint( $post ) {
		return hash( 'sha256', serialize( array( $post->post_title, $post->post_content, $post->post_excerpt ) ) );
	}

	private function can_apply_update( $original ) {
		clean_post_cache( $original->ID );
		$current = get_post( $original->ID );
		return $current && current_user_can( 'edit_post', $original->ID )
			&& $original->post_status === $current->post_status && $original->post_modified_gmt === $current->post_modified_gmt
			&& $original->post_title === $current->post_title && $original->post_content === $current->post_content
			&& $original->post_excerpt === $current->post_excerpt;
	}

	private function legacy_attachment_index( $post_id ) {
		$attachments = get_posts(
			array(
				'post_parent' => $post_id,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'fields'      => 'ids',
				'numberposts' => -1,
			)
		);
		$index = array();
		foreach ( $attachments as $id ) {
			$name = wp_basename( (string) get_attached_file( $id, true ) );
			if ( $name ) {
				$index[ $name ] = array_key_exists( $name, $index ) ? null : array( 'id' => $id );
			}
		}
		return $index;
	}

	private function previous_asset( $path ) {
		return $this->previous_assets[ $path ] ?? $this->legacy_assets[ sanitize_file_name( wp_basename( $path ) ) ] ?? null;
	}

	private function repair_existing_images( $post, $markdown_path, $files, $latest_time ) {
		$images = array();
		$image_extensions = self::get_asset_groups()['image'];
		foreach ( array_keys( $files ) as $path ) {
			if ( in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), $image_extensions, true ) ) {
				$name = sanitize_file_name( wp_basename( $path ) );
				$images[ $name ] = array_key_exists( $name, $images ) ? null : $path;
			}
		}

		$by_url = array();
		$by_id  = array();
		foreach ( $this->previous_assets as $path => $asset ) {
			$by_url[ $asset['url'] ] = $path;
			$by_id[ $asset['id'] ]   = $path;
		}

		$warnings = array();
		$repaired = array();
		$repair   = function ( $url, $alt = '', $id = 0 ) use ( $post, $files, $images, $by_url, $by_id, &$warnings, &$repaired ) {
			$name = sanitize_file_name( wp_basename( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) );
			$path = $by_id[ $id ] ?? $by_url[ $url ] ?? $images[ $name ] ?? null;
			if ( ! $path || ! $this->image_is_missing( $url ) ) {
				return null;
			}

			if ( array_key_exists( $path, $repaired ) ) {
				return $repaired[ $path ];
			}

			$hash = $this->previous_assets[ $path ]['hash'] ?? '';
			if ( ! isset( $files[ $path ] ) || ( $hash && $hash !== hash_file( 'sha256', $files[ $path ] ) ) ) {
				/* translators: %s: archive asset path. */
				$warnings[] = sprintf( __( 'Could not repair %s. Its matching image was not found in this version of the archive.', 'fangtao-md-io' ), $path );
				$repaired[ $path ] = null;
				return null;
			}

			$asset = $this->import_archive_asset( $path, $files[ $path ], $post->ID, $alt, false );
			if ( is_wp_error( $asset ) ) {
				$warnings[] = $asset->get_error_message();
				$asset = null;
			} else {
				unset( $this->missing_images[ $asset['url'] ] );
				if ( $this->image_is_missing( $asset['url'] ) ) {
					/* translators: %s: archive asset path. */
					$warnings[] = sprintf( __( 'The replacement for %s is not accessible.', 'fangtao-md-io' ), $path );
					$asset = null;
				}
			}
			$repaired[ $path ] = $asset;
			return $asset;
		};

		$tags          = new WP_HTML_Tag_Processor( $post->post_content );
		$first_image   = true;
		$body_cover    = null;
		$body_repaired = false;
		while ( $tags->next_tag( 'IMG' ) ) {
			$src = (string) $tags->get_attribute( 'src' );
			if ( ! $src ) {
				continue;
			}
			$replacement = $repair( $src, sanitize_text_field( (string) $tags->get_attribute( 'alt' ) ) );
			if ( $first_image ) {
				$body_cover = $replacement;
				$first_image = false;
			}
			if ( $replacement ) {
				$body_repaired = true;
				$tags->set_attribute( 'src', $replacement['url'] );
				$tags->remove_attribute( 'srcset' );
				$tags->remove_attribute( 'sizes' );
				if ( preg_match( '/\bwp-image-\d+\b/', (string) $tags->get_attribute( 'class' ), $class ) ) {
					$tags->remove_class( $class[0] );
					$tags->add_class( 'wp-image-' . $replacement['id'] );
				}
			}
		}

		$html     = $tags->get_updated_html();
		$cover_id = (int) get_post_thumbnail_id( $post );
		$cover    = $cover_id ? $repair( (string) wp_get_attachment_url( $cover_id ), '', $cover_id ) : $body_cover;
		$cover    = post_type_supports( $post->post_type, 'thumbnail' ) ? $cover : null;

		if ( $body_repaired || $cover ) {
			if ( ! $this->can_apply_update( $post ) ) {
				return new WP_Error( 'ftmzi_incremental_conflict', __( 'The matching content item changed during import. Import it again to recheck.', 'fangtao-md-io' ) );
			}
			if ( $html !== $post->post_content ) {
				$updated = wp_update_post( wp_slash( array( 'ID' => $post->ID, 'post_content' => $html, 'edit_date' => true ) ), true );
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
			}
			if ( $cover ) {
				$body_repaired = (bool) set_post_thumbnail( $post->ID, $cover['id'] ) || $body_repaired;
			}
			if ( $body_repaired ) {
				$this->save_import_state( $post->ID, $latest_time, array_replace( $this->previous_assets, array_filter( $repaired ) ) );
			}
		}

		return array(
			'id'        => $post->ID,
			'title'     => get_the_title( $post ),
			'file'      => $markdown_path,
			'operation' => $body_repaired ? 'repaired' : 'unchanged',
			'warnings'  => $warnings,
		);
	}

	private function image_is_missing( $url ) {
		if ( '' === $url ) {
			return true;
		}
		if ( isset( $this->missing_images[ $url ] ) ) {
			return $this->missing_images[ $url ];
		}

		$parts   = wp_parse_url( $url );
		$uploads = wp_get_upload_dir();
		$basedir = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$host    = $parts['host'] ?? '';
		$path    = rawurldecode( $parts['path'] ?? '' );

		if ( ! $host || in_array( $host, array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) ), true ) ) {
			$bases   = array( $uploads['baseurl'] );
			$content = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
			if ( 0 === strpos( $basedir, $content ) ) {
				$bases[] = content_url( substr( $basedir, strlen( $content ) ) );
			}
			foreach ( $bases as $base ) {
				if ( $host && $host !== wp_parse_url( $base, PHP_URL_HOST ) ) {
					continue;
				}
				$prefix = trailingslashit( rawurldecode( (string) wp_parse_url( $base, PHP_URL_PATH ) ) );
				if ( 0 === strpos( $path, $prefix ) ) {
					$relative = substr( $path, strlen( $prefix ) );
					if ( $relative && $relative === $this->normalize_archive_path( $relative ) ) {
						return $this->missing_images[ $url ] = ! is_file( $basedir . $relative );
					}
				}
			}
			return false;
		}

		// A transient network error, a permission error, or a redirect is not evidence of a missing file.
		$response = wp_safe_remote_head( $url, array( 'timeout' => 3, 'redirection' => 0 ) );
		return $this->missing_images[ $url ] = in_array( (int) wp_remote_retrieve_response_code( $response ), array( 404, 410 ), true );
	}

	/**
	 * Decode nested HTML entities commonly found in exported filenames.
	 *
	 * @param string $title Imported title.
	 * @return string
	 */
	private function decode_title_entities( $title ) {
		$title = (string) $title;

		for ( $pass = 0; $pass < 4; $pass++ ) {
			$decoded = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

			if ( $decoded === $title ) {
				break;
			}

			$title = $decoded;
		}

		return $title;
	}

	/**
	 * Replace local Markdown image references with media-library URLs.
	 *
	 * @param string $markdown            Markdown source.
	 * @param string $markdown_path       Archive-relative Markdown path.
	 * @param array  $files               Extracted file map.
	 * @param int    $post_id             Parent post ID.
	 * @param array  $warnings            Import warnings.
	 * @param int    $first_attachment_id First imported attachment ID.
	 * @return string|WP_Error
	 */
	private function replace_image_references( $markdown, $markdown_path, $files, $post_id, &$warnings, &$first_attachment_id, $import_remote_images ) {
		$pattern        = '/!\[([^\]]*)\]\(\s*(?:<([^>]+)>|([^\s\)]+))(?:\s+((["\']).*?\5))?\s*\)/u';
		$allowed_assets = self::get_allowed_asset_extensions();
		$import_error   = null;

		$result = preg_replace_callback(
			$pattern,
			function ( $matches ) use ( $markdown_path, $files, $post_id, &$warnings, &$first_attachment_id, &$import_error, $import_remote_images, $allowed_assets ) {
				$alt       = isset( $matches[1] ) ? sanitize_text_field( $matches[1] ) : '';
				$reference = ! empty( $matches[2] ) ? $matches[2] : $matches[3];

				if ( $this->is_external_reference( $reference ) && ! ( $import_remote_images && $this->is_remote_http_reference( $reference ) ) ) {
					return $matches[0];
				}

				if ( ! $this->is_external_reference( $reference ) && ! in_array( $this->reference_extension( $reference ), $allowed_assets, true ) ) {
					return $matches[0];
				}

				$imported = $this->is_remote_http_reference( $reference )
					? $this->import_remote_image_reference( $reference, $post_id, $alt )
					: $this->import_image_reference( $reference, $markdown_path, $files, $post_id, $alt );

				if ( is_wp_error( $imported ) ) {
					$warnings[] = $imported->get_error_message();
					if ( null === $import_error ) {
						$import_error = $imported;
					}
					return $matches[0];
				}

				if ( ! $first_attachment_id ) {
					$first_attachment_id = $imported['id'];
				}

				$title = ! empty( $matches[4] ) ? ' ' . $matches[4] : '';

				return sprintf(
					'![%1$s](%2$s%3$s)',
					$matches[1],
					$imported['url'],
					$title
				);
			},
			$markdown
		);

		if ( $import_error ) {
			return $import_error;
		}

		if ( null === $result ) {
			return new WP_Error( 'ftmzi_image_reference', __( 'Could not process Markdown image references.', 'fangtao-md-io' ) );
		}

		return $result;
	}

	/**
	 * Remove content and attachments created by a failed document import.
	 *
	 * @param int $post_id Imported post ID.
	 * @return void
	 */
	private function delete_failed_import( $post_id ) {
		$attachments = get_posts(
			array(
				'post_parent' => $post_id,
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'fields'      => 'ids',
				'numberposts' => -1,
			)
		);

		foreach ( $attachments as $attachment_id ) {
			wp_delete_attachment( $attachment_id, true );
		}

		foreach ( $this->media_cache as $cache_key => $asset ) {
			if ( ! empty( $asset['id'] ) && in_array( (int) $asset['id'], $attachments, true ) ) {
				unset( $this->media_cache[ $cache_key ] );
			}
		}

		wp_delete_post( $post_id, true );
	}

	/**
	 * Import local assets referenced by Markdown links and media shortcodes.
	 *
	 * @param string $markdown      Markdown source.
	 * @param string $markdown_path Archive-relative Markdown path.
	 * @param array  $files         Extracted file map.
	 * @param int    $post_id       Parent post ID.
	 * @param array  $warnings      Import warnings.
	 * @return string
	 */
	private function replace_asset_references( $markdown, $markdown_path, $files, $post_id, &$warnings ) {
		$allowed_assets = self::get_allowed_asset_extensions();
		$link_pattern   = '/(?<!!)\[([^\]]+)\]\(\s*(?:<([^>]+)>|([^\s\)]+))(?:\s+((["\']).*?\5))?\s*\)/u';

		$markdown = preg_replace_callback(
			$link_pattern,
			function ( $matches ) use ( $markdown_path, $files, $post_id, &$warnings, $allowed_assets ) {
				$reference = ! empty( $matches[2] ) ? $matches[2] : $matches[3];

				if ( $this->is_external_reference( $reference ) || ! in_array( $this->reference_extension( $reference ), $allowed_assets, true ) ) {
					return $matches[0];
				}

				$imported = $this->import_asset_reference( $reference, $markdown_path, $files, $post_id, '' );

				if ( is_wp_error( $imported ) ) {
					$warnings[] = $imported->get_error_message();
					return $matches[0];
				}

				$title = ! empty( $matches[4] ) ? ' ' . $matches[4] : '';

				return sprintf( '[%1$s](%2$s%3$s)', $matches[1], $imported['url'], $title );
			},
			$markdown
		);

		return preg_replace_callback(
			'/\[(video|audio)\b([^\]]*)\]/iu',
			function ( $matches ) use ( $markdown_path, $files, $post_id, &$warnings, $allowed_assets ) {
				$attributes = preg_replace_callback(
					'/\b(src|mp4|m4v|mov|webm|ogv|wmv|mp3|m4a|ogg|wav)=(["\'])(.*?)\2/iu',
					function ( $attribute ) use ( $markdown_path, $files, $post_id, &$warnings, $allowed_assets ) {
						$reference = $attribute[3];

						if ( $this->is_external_reference( $reference ) || ! in_array( $this->reference_extension( $reference ), $allowed_assets, true ) ) {
							return $attribute[0];
						}

						$imported = $this->import_asset_reference( $reference, $markdown_path, $files, $post_id, '' );

						if ( is_wp_error( $imported ) ) {
							$warnings[] = $imported->get_error_message();
							return $attribute[0];
						}

						return $attribute[1] . '=' . $attribute[2] . $imported['url'] . $attribute[2];
					},
					$matches[2]
				);

				return '[' . strtolower( $matches[1] ) . $attributes . ']';
			},
			$markdown
		);
	}

	/**
	 * Import one archive image reference.
	 *
	 * @param string $reference     Markdown image reference.
	 * @param string $markdown_path Archive-relative Markdown path.
	 * @param array  $files         Extracted file map.
	 * @param int    $post_id       Parent post ID.
	 * @param string $alt           Image alt text.
	 * @return array|WP_Error
	 */
	private function import_image_reference( $reference, $markdown_path, $files, $post_id, $alt ) {
		return $this->import_asset_reference( $reference, $markdown_path, $files, $post_id, $alt );
	}

	/**
	 * Import one archive asset reference through the Media Library.
	 *
	 * @param string $reference     Asset reference.
	 * @param string $markdown_path Archive-relative Markdown path.
	 * @param array  $files         Extracted file map.
	 * @param int    $post_id       Parent post ID.
	 * @param string $alt           Optional image alt text.
	 * @return array|WP_Error
	 */
	private function import_asset_reference( $reference, $markdown_path, $files, $post_id, $alt ) {
		$reference = rawurldecode( preg_replace( '/[?#].*$/', '', $reference ) );
		$base_dir  = dirname( $markdown_path );
		$base_dir  = '.' === $base_dir ? '' : $base_dir;
		$resolved  = $this->normalize_archive_path( $reference, $base_dir );

		if ( false === $resolved || empty( $files[ $resolved ] ) ) {
			$root_path = $this->normalize_archive_path( ltrim( $reference, '/' ) );
			$resolved  = $root_path && ! empty( $files[ $root_path ] ) ? $root_path : $resolved;
		}

		if ( false === $resolved || empty( $files[ $resolved ] ) ) {
			return new WP_Error(
				'ftmzi_missing_asset',
				sprintf(
					/* translators: %s: asset reference. */
					__( 'Asset was not found in the imported files: %s', 'fangtao-md-io' ),
					sanitize_text_field( $reference )
				)
			);
		}

		return $this->import_archive_asset( $resolved, $files[ $resolved ], $post_id, $alt );
	}

	private function import_archive_asset( $resolved, $source_file, $post_id, $alt, $reuse = true ) {
		if ( isset( $this->media_cache[ $resolved ] ) ) {
			return $this->document_assets[ $resolved ] = $this->media_cache[ $resolved ];
		}

		$hash     = hash_file( 'sha256', $source_file );
		$previous = $reuse ? $this->previous_asset( $resolved ) : null;
		$id       = (int) ( $previous['id'] ?? 0 );
		if ( $hash && $id && 'attachment' === get_post_type( $id ) ) {
			$url           = wp_get_attachment_url( $id );
			$previous_hash = $previous['hash'] ?? '';
			if ( ! $previous_hash ) {
				$file          = wp_get_original_image_path( $id, true ) ?: get_attached_file( $id, true );
				$previous_hash = $file && is_file( $file ) ? hash_file( 'sha256', $file ) : '';
			}

			if ( $hash === $previous_hash && $url && ! $this->image_is_missing( $previous['url'] ?? $url ) && ! $this->image_is_missing( $url ) ) {
				$asset = array( 'id' => $id, 'url' => $url, 'hash' => $hash );
				$this->media_cache[ $resolved ] = $asset;
				return $this->document_assets[ $resolved ] = $asset;
			}
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$temp_file = wp_tempnam( basename( $resolved ) );

		if ( ! $temp_file || ! copy( $source_file, $temp_file ) ) {
			return new WP_Error(
				'ftmzi_prepare_asset',
				sprintf(
					/* translators: %s: asset path. */
					__( 'Could not prepare the asset: %s', 'fangtao-md-io' ),
					$resolved
				)
			);
		}

		$xmp_result = $this->maybe_strip_jpeg_xmp_metadata( $temp_file );

		if ( is_wp_error( $xmp_result ) ) {
			wp_delete_file( $temp_file );
			return $xmp_result;
		}

		$file_array = array(
			'name'     => sanitize_file_name( basename( $resolved ) ),
			'tmp_name' => $temp_file,
		);
		$restore_oss_filter = $this->suspend_unconfigured_oss_filter();

		$attachment_ready = true;

		try {
			$attachment_id = media_handle_sideload( $file_array, $post_id );

			if ( ! is_wp_error( $attachment_id ) ) {
				$attachment_ready = $this->ensure_attachment_ready( $attachment_id );
			}
		} catch ( Throwable $exception ) {
			wp_delete_file( $temp_file );

			return new WP_Error(
				'ftmzi_media_import',
				sprintf(
					/* translators: 1: asset path, 2: media import error. */
					__( 'Asset import failed (%1$s): %2$s', 'fangtao-md-io' ),
					$resolved,
					$exception->getMessage()
				)
			);
		} finally {
			if ( $restore_oss_filter ) {
				add_filter( 'wp_generate_attachment_metadata', 'oss_upload_thumbs', 100 );
			}
		}

		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $temp_file );
			return $attachment_id;
		}

		if ( is_wp_error( $attachment_ready ) ) {
			wp_delete_attachment( $attachment_id, true );
			return $attachment_ready;
		}

		if ( $alt && wp_attachment_is_image( $attachment_id ) ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
		}

		$url = wp_get_attachment_url( $attachment_id );

		if ( ! $url ) {
			return new WP_Error(
				'ftmzi_attachment_url',
				__( 'The asset was added to the Media Library, but its URL could not be retrieved.', 'fangtao-md-io' )
			);
		}

		$this->media_cache[ $resolved ] = array(
			'id'   => (int) $attachment_id,
			'url'  => esc_url_raw( $url ),
			'hash' => $hash,
		);

		return $this->document_assets[ $resolved ] = $this->media_cache[ $resolved ];
	}

	/**
	 * Import a remote HTTP image through the WordPress media pipeline.
	 *
	 * @param string $reference Remote image URL.
	 * @param int    $post_id   Parent post ID.
	 * @param string $alt       Image alt text.
	 * @return array|WP_Error
	 */
	private function import_remote_image_reference( $reference, $post_id, $alt ) {
		$limits    = self::get_limits();
		$url       = esc_url_raw( $reference );
		$cache_key = 'remote:' . $url;

		if ( isset( $this->media_cache[ $cache_key ] ) ) {
			return $this->media_cache[ $cache_key ];
		}

		if ( ! wp_http_validate_url( $url ) ) {
			return new WP_Error( 'ftmzi_remote_image_url', __( 'The remote image address is unsafe or invalid.', 'fangtao-md-io' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$temp_file = wp_tempnam( 'ftmzi-remote-image' );

		if ( ! $temp_file ) {
			return new WP_Error( 'ftmzi_remote_image_temp', __( 'Could not create a temporary file for the remote image.', 'fangtao-md-io' ) );
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 20,
				'stream'              => true,
				'filename'            => $temp_file,
				'limit_response_size' => $limits['asset_size'] + 1,
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			$error_message = is_wp_error( $response )
				? $response->get_error_message()
				: sprintf(
					/* translators: %d: HTTP response code. */
					__( 'HTTP status code %d', 'fangtao-md-io' ),
					wp_remote_retrieve_response_code( $response )
				);
			wp_delete_file( $temp_file );

			return new WP_Error(
				'ftmzi_remote_image_download',
				sprintf(
					/* translators: 1: image URL, 2: download error. */
					__( 'Remote image download failed (%1$s): %2$s', 'fangtao-md-io' ),
					$url,
					$error_message
				)
			);
		}

		$remote_size = filesize( $temp_file );

		if ( false === $remote_size || $remote_size > $limits['asset_size'] ) {
			wp_delete_file( $temp_file );
			return new WP_Error(
				'ftmzi_remote_image_size',
				/* translators: %s: maximum size of a downloaded image. */
				sprintf( __( 'The remote image exceeds the %s limit.', 'fangtao-md-io' ), size_format( $limits['asset_size'] ) )
			);
		}

		$mime       = wp_get_image_mime( $temp_file );
		$extensions = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
			'image/avif' => 'avif',
		);

		if ( ! isset( $extensions[ $mime ] ) ) {
			wp_delete_file( $temp_file );
			return new WP_Error( 'ftmzi_remote_image_type', __( 'The remote file is not a supported image format.', 'fangtao-md-io' ) );
		}

		if ( ! in_array( $extensions[ $mime ], self::get_allowed_asset_extensions(), true ) ) {
			wp_delete_file( $temp_file );
			return new WP_Error( 'ftmzi_remote_image_extension', __( 'The remote image format is not enabled in Import Settings.', 'fangtao-md-io' ) );
		}

		$url_path = wp_parse_url( $url, PHP_URL_PATH );
		$basename = sanitize_file_name( basename( (string) $url_path ) );
		$basename = pathinfo( $basename, PATHINFO_FILENAME );
		$filename   = ( $basename ? $basename : 'remote-image' ) . '.' . $extensions[ $mime ];
		$xmp_result = $this->maybe_strip_jpeg_xmp_metadata( $temp_file );

		if ( is_wp_error( $xmp_result ) ) {
			wp_delete_file( $temp_file );
			return $xmp_result;
		}

		$file_array = array(
			'name'     => $filename,
			'tmp_name' => $temp_file,
		);
		$restore_oss_filter = $this->suspend_unconfigured_oss_filter();

		$attachment_ready = true;

		try {
			$attachment_id = media_handle_sideload( $file_array, $post_id );

			if ( ! is_wp_error( $attachment_id ) ) {
				$attachment_ready = $this->ensure_attachment_ready( $attachment_id );
			}
		} catch ( Throwable $exception ) {
			wp_delete_file( $temp_file );
			return new WP_Error( 'ftmzi_remote_image_import', $exception->getMessage() );
		} finally {
			if ( $restore_oss_filter ) {
				add_filter( 'wp_generate_attachment_metadata', 'oss_upload_thumbs', 100 );
			}
		}

		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $temp_file );
			return $attachment_id;
		}

		if ( is_wp_error( $attachment_ready ) ) {
			wp_delete_attachment( $attachment_id, true );
			return $attachment_ready;
		}

		if ( $alt ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
		}

		$attachment_url = wp_get_attachment_url( $attachment_id );

		if ( ! $attachment_url ) {
			return new WP_Error( 'ftmzi_remote_attachment_url', __( 'The remote image was added to the Media Library, but its URL could not be retrieved.', 'fangtao-md-io' ) );
		}

		$this->media_cache[ $cache_key ] = array(
			'id'  => (int) $attachment_id,
			'url' => esc_url_raw( $attachment_url ),
		);

		return $this->media_cache[ $cache_key ];
	}

	/**
	 * Remove JPEG XMP APP1 segments from a temporary import file when enabled.
	 *
	 * EXIF APP1 segments and the source archive remain unchanged.
	 *
	 * @param string $file_path Temporary image path.
	 * @return true|WP_Error
	 */
	private function maybe_strip_jpeg_xmp_metadata( $file_path ) {
		if ( ! get_option( self::IGNORE_XMP_METADATA_OPTION, false ) ) {
			return true;
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Stream JPEG segments without retaining the full temporary image in memory.
		$input = @fopen( $file_path, 'rb' );

		if ( ! $input ) {
			return new WP_Error( 'ftmzi_xmp_read', __( 'Could not read the temporary JPEG file while removing XMP metadata.', 'fangtao-md-io' ) );
		}

		$signature = $this->read_stream_bytes( $input, 2 );

		if ( "\xFF\xD8" !== $signature ) {
			fclose( $input );
			return true;
		}

		$output_path = wp_tempnam( 'ftmzi-jpeg-xmp' );
		$output      = $output_path ? @fopen( $output_path, 'wb' ) : false;

		if ( ! $output ) {
			fclose( $input );
			if ( $output_path ) {
				wp_delete_file( $output_path );
			}
			return new WP_Error( 'ftmzi_xmp_temp', __( 'Could not create a temporary JPEG file while removing XMP metadata.', 'fangtao-md-io' ) );
		}

		fwrite( $output, $signature );
		$removed = false;
		$error   = null;

		while ( ! feof( $input ) ) {
			$prefix = $this->read_stream_bytes( $input, 1 );

			if ( '' === $prefix ) {
				break;
			}

			if ( "\xFF" !== $prefix ) {
				fwrite( $output, $prefix );
				stream_copy_to_stream( $input, $output );
				break;
			}

			$marker_bytes = $prefix;
			do {
				$marker = $this->read_stream_bytes( $input, 1 );
				$marker_bytes .= $marker;
			} while ( "\xFF" === $marker );

			if ( '' === $marker ) {
				$error = new WP_Error( 'ftmzi_xmp_invalid_jpeg', __( 'The temporary JPEG file ended unexpectedly while removing XMP metadata.', 'fangtao-md-io' ) );
				break;
			}

			$marker_code = ord( $marker );

			if ( 0xDA === $marker_code || 0xD9 === $marker_code ) {
				fwrite( $output, $marker_bytes );
				stream_copy_to_stream( $input, $output );
				break;
			}

			if ( 0x01 === $marker_code || 0xD8 === $marker_code || ( $marker_code >= 0xD0 && $marker_code <= 0xD7 ) ) {
				fwrite( $output, $marker_bytes );
				continue;
			}

			$length_bytes = $this->read_stream_bytes( $input, 2 );

			if ( 2 !== strlen( $length_bytes ) ) {
				$error = new WP_Error( 'ftmzi_xmp_invalid_jpeg', __( 'The temporary JPEG file contains an invalid metadata segment.', 'fangtao-md-io' ) );
				break;
			}

			$length_data = unpack( 'nlength', $length_bytes );
			$length      = isset( $length_data['length'] ) ? (int) $length_data['length'] : 0;

			if ( $length < 2 ) {
				$error = new WP_Error( 'ftmzi_xmp_invalid_jpeg', __( 'The temporary JPEG file contains an invalid metadata segment.', 'fangtao-md-io' ) );
				break;
			}

			$payload = $this->read_stream_bytes( $input, $length - 2 );

			if ( strlen( $payload ) !== $length - 2 ) {
				$error = new WP_Error( 'ftmzi_xmp_invalid_jpeg', __( 'The temporary JPEG file ended unexpectedly while removing XMP metadata.', 'fangtao-md-io' ) );
				break;
			}

			if ( 0xE1 === $marker_code && $this->is_xmp_app1_payload( $payload ) ) {
				$removed = true;
				continue;
			}

			fwrite( $output, $marker_bytes . $length_bytes . $payload );
		}

		fclose( $input );
		fclose( $output );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		if ( $error ) {
			wp_delete_file( $output_path );
			return $error;
		}

		if ( $removed && ! @copy( $output_path, $file_path ) ) {
			wp_delete_file( $output_path );
			return new WP_Error( 'ftmzi_xmp_write', __( 'Could not update the temporary JPEG file after removing XMP metadata.', 'fangtao-md-io' ) );
		}

		wp_delete_file( $output_path );
		return true;
	}

	/**
	 * Read an exact number of bytes from a stream unless EOF is reached.
	 *
	 * @param resource $stream Open stream.
	 * @param int      $length Number of bytes.
	 * @return string
	 */
	private function read_stream_bytes( $stream, $length ) {
		$data = '';

		while ( strlen( $data ) < $length && ! feof( $stream ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read only the requested bytes from an open JPEG stream.
			$chunk = fread( $stream, $length - strlen( $data ) );

			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			$data .= $chunk;
		}

		return $data;
	}

	/**
	 * Determine whether an APP1 payload contains standard or extended XMP data.
	 *
	 * @param string $payload APP1 payload.
	 * @return bool
	 */
	private function is_xmp_app1_payload( $payload ) {
		$standard_header = "http://ns.adobe.com/xap/1.0/\x00";
		$extended_header = "http://ns.adobe.com/xmp/extension/\x00";
		$payload_start   = substr( $payload, 0, 512 );

		return 0 === strncmp( $payload, $standard_header, strlen( $standard_header ) )
			|| 0 === strncmp( $payload, $extended_header, strlen( $extended_header ) )
			|| false !== strpos( $payload_start, '<x:xmpmeta' )
			|| false !== strpos( $payload_start, '<?xpacket' );
	}

	/**
	 * Confirm an imported image has finished WordPress metadata generation.
	 *
	 * Some storage filters can return an attachment before its image metadata is
	 * present. The Media Library then keeps showing an unfinished upload. Images
	 * imported here must have local metadata before the importer accepts them.
	 *
	 * @param int $attachment_id Attachment ID created by this import.
	 * @return true|WP_Error
	 */
	private function ensure_attachment_ready( $attachment_id ) {
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return true;
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );

		if ( is_array( $metadata ) && ! empty( $metadata['file'] ) ) {
			return true;
		}

		$file = get_attached_file( $attachment_id );

		if ( ! $file || ! is_readable( $file ) ) {
			return new WP_Error( 'ftmzi_attachment_file', __( 'The image was added to the Media Library, but its local file could not be read.', 'fangtao-md-io' ) );
		}

		$metadata = wp_generate_attachment_metadata( $attachment_id, $file );

		if ( ! is_array( $metadata ) || empty( $metadata['file'] ) ) {
			return new WP_Error( 'ftmzi_attachment_metadata', __( 'Image processing did not complete, so the image was not saved to the Media Library.', 'fangtao-md-io' ) );
		}

		wp_update_attachment_metadata( $attachment_id, $metadata );

		return true;
	}

	/**
	 * Resolve a Front Matter status without bypassing WordPress capabilities.
	 *
	 * @param array  $meta           Front Matter metadata.
	 * @param string $post_type      Destination post type.
	 * @param string $default_status Status selected in the import form.
	 * @return string
	 */
	private function front_matter_status( $meta, $post_type, $default_status ) {
		$status = ! empty( $meta['status'] ) ? sanitize_key( $meta['status'] ) : $default_status;

		if ( ! in_array( $status, array( 'draft', 'pending', 'private', 'publish', 'future' ), true ) ) {
			return $default_status;
		}

		$post_object = get_post_type_object( $post_type );

		if ( in_array( $status, array( 'private', 'publish', 'future' ), true ) && ( ! $post_object || ! current_user_can( $post_object->cap->publish_posts ) ) ) {
			return 'draft';
		}

		return $status;
	}

	/**
	 * Apply post categories and tags from Front Matter.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type.
	 * @param array  $meta      Front Matter metadata.
	 * @param array  $warnings  Import warnings.
	 * @return void
	 */
	private function apply_front_matter_terms( $post_id, $post_type, $meta, &$warnings ) {
		if ( 'post' !== $post_type ) {
			return;
		}

		$category_value = ! empty( $meta['categories'] ) ? $meta['categories'] : ( ! empty( $meta['category'] ) ? $meta['category'] : '' );

		if ( $category_value ) {
			$category_ids = array();

			foreach ( $this->markdown->parse_list( $category_value ) as $category ) {
				$term = ctype_digit( $category ) ? term_exists( absint( $category ), 'category' ) : term_exists( $category, 'category' );

				if ( ! $term && current_user_can( 'manage_categories' ) ) {
					$term = wp_insert_term( $category, 'category' );
				}

				if ( is_wp_error( $term ) ) {
					$warnings[] = $term->get_error_message();
				} elseif ( $term ) {
					$category_ids[] = (int) ( is_array( $term ) ? $term['term_id'] : $term );
				}
			}

			if ( $category_ids ) {
				$result = wp_set_post_categories( $post_id, array_values( array_unique( $category_ids ) ), false );
				if ( is_wp_error( $result ) ) {
					$warnings[] = $result->get_error_message();
				}
			}
		}

		$tag_value = ! empty( $meta['tags'] ) ? $meta['tags'] : ( ! empty( $meta['tag'] ) ? $meta['tag'] : '' );

		if ( $tag_value ) {
			$result = wp_set_post_tags( $post_id, $this->markdown->parse_list( $tag_value ), false );
			if ( is_wp_error( $result ) ) {
				$warnings[] = $result->get_error_message();
			}
		}
	}

	/**
	 * Determine whether a reference is a remote HTTP(S) URL.
	 *
	 * @param string $reference Image reference.
	 * @return bool
	 */
	private function is_remote_http_reference( $reference ) {
		return (bool) preg_match( '~^https?://~i', trim( $reference ) );
	}

	/**
	 * Return the normalized extension from an asset reference.
	 *
	 * @param string $reference Asset reference.
	 * @return string
	 */
	private function reference_extension( $reference ) {
		$path = preg_replace( '/[?#].*$/', '', rawurldecode( trim( $reference ) ) );

		return strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
	}

	/**
	 * Prevent an enabled but incomplete OSS setup from breaking local imports.
	 *
	 * @return bool Whether the filter should be restored after sideloading.
	 */
	private function suspend_unconfigured_oss_filter() {
		if (
			! function_exists( 'oss_upload_thumbs' ) ||
			false === has_filter( 'wp_generate_attachment_metadata', 'oss_upload_thumbs' )
		) {
			return false;
		}

		$options        = get_option( 'oss_options', array() );
		$has_access_key = ! empty( $options['accessKeyId'] ) && ! empty( $options['accessKeySecret'] );
		$has_role       = ! empty( $options['role_name'] );
		$has_bucket     = ! empty( $options['bucket'] );

		if ( $has_bucket && ( $has_access_key || $has_role ) ) {
			return false;
		}

		remove_filter( 'wp_generate_attachment_metadata', 'oss_upload_thumbs', 100 );

		return true;
	}

	/**
	 * Normalize a path while preventing traversal outside the archive root.
	 *
	 * @param string $path     Path to normalize.
	 * @param string $base_dir Optional archive-relative base directory.
	 * @return string|false
	 */
	private function normalize_archive_path( $path, $base_dir = '' ) {
		$path = str_replace( '\\', '/', $path );

		if ( false !== strpos( $path, "\0" ) || preg_match( '#^(?:/|[A-Za-z]:/)#', $path ) ) {
			return false;
		}

		$combined = $base_dir ? trailingslashit( $base_dir ) . $path : $path;
		$segments = explode( '/', $combined );
		$clean    = array();

		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}

			if ( '..' === $segment ) {
				if ( empty( $clean ) ) {
					return false;
				}
				array_pop( $clean );
				continue;
			}

			$clean[] = $segment;
		}

		return implode( '/', $clean );
	}

	/**
	 * Determine whether a reference should remain remote.
	 *
	 * @param string $reference Image reference.
	 * @return bool
	 */
	private function is_external_reference( $reference ) {
		return (bool) preg_match( '~^(?:[a-z][a-z0-9+.-]*:|//|\#)~i', trim( $reference ) );
	}

	/**
	 * Detect symbolic links stored in ZIP metadata.
	 *
	 * @param ZipArchive $zip   ZIP instance.
	 * @param int        $index Entry index.
	 * @return bool
	 */
	private function is_zip_symlink( $zip, $index ) {
		$operations = 0;
		$attributes = 0;

		if ( ! $zip->getExternalAttributesIndex( $index, $operations, $attributes ) ) {
			return false;
		}

		return 0120000 === ( ( $attributes >> 16 ) & 0170000 );
	}

	/**
	 * Remove an importer-owned temporary directory.
	 *
	 * @param string $directory Temporary directory.
	 * @return void
	 */
	private function remove_directory( $directory ) {
		if ( ! is_dir( $directory ) || is_link( $directory ) || 0 !== strpos( basename( $directory ), 'ftmzi-' ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$filesystem = new WP_Filesystem_Direct( null );
		$iterator   = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				$filesystem->rmdir( $item->getPathname() );
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}

		$filesystem->rmdir( $directory );
	}
}
