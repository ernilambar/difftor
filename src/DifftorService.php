<?php

/**
 * DifftorService
 *
 * @package Difftor
 */

namespace Nilambar\Difftor;

use Jfcherng\Diff\DiffHelper;
use Nilambar\Difftor\Exception\DifftorException;
use Nilambar\Difftor\Exception\SourceNotFoundException;
use Nilambar\Difftor\Utils\FileUtils;
use Nilambar\Difftor\Utils\HtmlUtils;
use Nilambar\Difftor\Utils\PathUtils;
use Nilambar\Difftor\Utils\ZipUtils;

/**
 * DifftorService Class.
 *
 * Core service class that handles diff generation without CLI dependencies.
 *
 * @since 1.0.0
 */
class DifftorService
{
	/**
	 * List of file extensions to ignore from diff (binary files).
	 *
	 * @since 1.0.0
	 *
	 * @var array
	 */
	private $ignored_extensions = [
		'7z',
		'ai',
		'avi',
		'bmp',
		'db',
		'doc',
		'docx',
		'dll',
		'dylib',
		'eot',
		'flv',
		'gif',
		'gz',
		'ico',
		'jpeg',
		'jpg',
		'mo',
		'mov',
		'mp3',
		'mp4',
		'otf',
		'pdf',
		'png',
		'ppt',
		'pptx',
		'psd',
		'rar',
		'sketch',
		'so',
		'sqlite',
		'sqlite3',
		'svg',
		'tar',
		'ttf',
		'webp',
		'wmv',
		'woff',
		'woff2',
		'xls',
		'xlsx',
		'zip',
	];

	/**
	 * Maximum download size in bytes.
	 *
	 * @since 2.0.0
	 *
	 * @var int
	 */
	private $max_download_size;

	/**
	 * Maximum uncompressed extracted size in bytes.
	 *
	 * @since 2.0.0
	 *
	 * @var int
	 */
	private $max_extracted_size;

	/**
	 * Maximum number of files inside a zip archive.
	 *
	 * @since 2.0.0
	 *
	 * @var int
	 */
	private $max_file_count;

	/**
	 * Constructor.
	 *
	 * @since 2.0.0
	 *
	 * @param array $options Optional keys: max_download_size, max_extracted_size, max_file_count.
	 */
	public function __construct(array $options = [])
	{
		$this->max_download_size  = $options['max_download_size'] ?? ZipUtils::DEFAULT_MAX_DOWNLOAD_SIZE;
		$this->max_extracted_size = $options['max_extracted_size'] ?? ZipUtils::DEFAULT_MAX_EXTRACTED_SIZE;
		$this->max_file_count     = $options['max_file_count'] ?? ZipUtils::DEFAULT_MAX_FILE_COUNT;
	}

	/**
	 * Prepare source (URL, directory, or zip file) for diff comparison.
	 *
	 * Handles three types of sources:
	 * - URLs (http/https only): Downloads and extracts zip file to temp directory
	 * - Local directories: Returns directory path directly
	 * - Local zip files: Extracts to temp directory
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Path to source (URL, directory, or zip file).
	 * @return array Array with 'directory' and 'is_temp' keys.
	 * @throws SourceNotFoundException When the path is not a valid source type.
	 * @throws DifftorException On download or extraction failures.
	 */
	public function prepareSource($path)
	{
		if (PathUtils::isUrl($path)) {
			$dir = ZipUtils::downloadAndExtractZip($path, $this->max_download_size, $this->max_extracted_size, $this->max_file_count);
			return [
				'directory' => $dir,
				'is_temp'   => true,
			];
		}

		if (PathUtils::isLocalDirectory($path)) {
			return [
				'directory' => $path,
				'is_temp'   => false,
			];
		}

		if (PathUtils::isLocalZip($path)) {
			$dir = ZipUtils::extractLocalZip($path, $this->max_extracted_size, $this->max_file_count);
			return [
				'directory' => $dir,
				'is_temp'   => true,
			];
		}

		throw new SourceNotFoundException(sprintf('Source is not a valid http(s) URL, local directory, or zip file: %s', $path));
	}

	/**
	 * Generate diff HTML file between two sources.
	 *
	 * @since 1.0.0
	 *
	 * @param string $old_source Old source path (URL, directory, or zip).
	 * @param string $new_source New source path (URL, directory, or zip).
	 * @param string $output_dir Output directory for HTML file. Defaults to system temp.
	 * @return string HTML file path.
	 * @throws SourceNotFoundException When a source is not a valid type.
	 * @throws DifftorException On download, extraction, or output failure.
	 */
	public function generateDiff($old_source, $new_source, $output_dir = null)
	{
		$old_trimmed = trim($old_source, " \n\r\t\v\x00");
		$new_trimmed = trim($new_source, " \n\r\t\v\x00");

		$path1 = PathUtils::normalizePath($old_trimmed);
		$path2 = PathUtils::normalizePath($new_trimmed);

		$result1     = $this->prepareSource($path1);
		$dir1        = $result1['directory'];
		$is_temp_dir = $result1['is_temp'];

		try {
			$result2 = $this->prepareSource($path2);
		} catch (DifftorException $e) {
			if ($is_temp_dir) {
				FileUtils::cleanupTempDirectory($dir1);
			}
			throw $e;
		}

		$dir2         = $result2['directory'];
		$is_temp_dir2 = $result2['is_temp'];

		if (null === $output_dir) {
			$temp_base  = sys_get_temp_dir();
			$output_dir = $temp_base . DIRECTORY_SEPARATOR . 'difftor' . DIRECTORY_SEPARATOR;
		}

		if (! is_dir($output_dir) && ! mkdir($output_dir, 0755, true) && ! is_dir($output_dir)) {
			if ($is_temp_dir) {
				FileUtils::cleanupTempDirectory($dir1);
			}
			if ($is_temp_dir2) {
				FileUtils::cleanupTempDirectory($dir2);
			}
			throw new DifftorException(sprintf('Failed to create output directory: %s', $output_dir));
		}

		try {
			$label     = HtmlUtils::buildDiffLabel($old_trimmed, $new_trimmed);
			$html_file = $this->generateDiffHtml($dir1, $dir2, $output_dir, $label);
		} finally {
			if ($is_temp_dir) {
				FileUtils::cleanupTempDirectory($dir1);
			}
			if ($is_temp_dir2) {
				FileUtils::cleanupTempDirectory($dir2);
			}
		}

		return $html_file;
	}

	/**
	 * Generate HTML diff file between two directories.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dir1 First directory path.
	 * @param string $dir2 Second directory path.
	 * @param string $cache_dir Cache directory path.
	 * @param string $label Human-readable diff label for the title / heading.
	 * @return string HTML file path.
	 * @throws DifftorException When the output file cannot be written.
	 */
	private function generateDiffHtml($dir1, $dir2, $cache_dir, $label)
	{
		$files1 = FileUtils::getDirectoryFiles($dir1);
		$files2 = FileUtils::getDirectoryFiles($dir2);

		$all_files = array_unique(array_merge(array_keys($files1), array_keys($files2)));
		sort($all_files);

		$added_files   = [];
		$removed_files = [];
		$html_parts    = [];
		$diff_files    = []; // Track files with diffs for TOC.
		$lines_added   = 0;
		$lines_removed = 0;

		foreach ($all_files as $relative_path) {
			$file_path1 = $files1[ $relative_path ] ?? null;
			$file_path2 = $files2[ $relative_path ] ?? null;

			// Check if file should be ignored from diff (includes system files and binary files).
			$should_ignore = false;
			if ($file_path1 && FileUtils::shouldIgnoreFile($file_path1, $this->ignored_extensions)) {
				$should_ignore = true;
			} elseif ($file_path2 && FileUtils::shouldIgnoreFile($file_path2, $this->ignored_extensions)) {
				$should_ignore = true;
			}

			if ($file_path1 && $file_path2) {
				// Both files exist.
				if ($should_ignore) {
					// Skip binary files and system files from diff - we can't meaningfully diff them.
					continue;
				}

				// Compare text files.
				$content1 = FileUtils::readFileAsUtf8($file_path1);
				$content2 = FileUtils::readFileAsUtf8($file_path2);

				if (false === $content1 || false === $content2) {
					// Skip files that can't be read.
					continue;
				}

				if ($content1 === $content2) {
					continue; // Skip identical files.
				}

				$diff_html      = DiffHelper::calculate($content1, $content2, 'Inline');
				$stats          = DiffHelper::getStatistics();
				$lines_added   += (int) ($stats['inserted'] ?? 0);
				$lines_removed += (int) ($stats['deleted'] ?? 0);
				$file_id        = HtmlUtils::generateFileId($relative_path);
				$diff_files[]   = [
					'id'       => $file_id,
					'path'     => $relative_path,
					'old_path' => $relative_path,
					'new_path' => $relative_path,
				];
				$html_parts[] = '<div class="file-diff" id="' . htmlspecialchars($file_id, ENT_QUOTES, 'UTF-8') . '">';
				$html_parts[] = '<h2 class="file-name">' . htmlspecialchars($relative_path, ENT_QUOTES, 'UTF-8') . '</h2>';
				$html_parts[] = $diff_html;
				$html_parts[] = '</div>';
			} elseif ($file_path1) {
				// File only exists in first directory.
				// System files are still added to summary but won't have diff sections.
				$removed_files[] = $relative_path;
			} else {
				// File only exists in second directory.
				// System files are still added to summary but won't have diff sections.
				$added_files[] = $relative_path;
			}
		}

		// Detect folder renames by checking if only first-level folder name differs.
		$renamed_diffs   = [];
		$matched_removed = [];
		$matched_added   = [];

		foreach ($removed_files as $removed_path) {
			// Normalize path separators.
			$removed_path_normalized = str_replace('\\', '/', $removed_path);

			// Get path after first directory component.
			$path_parts = explode('/', $removed_path_normalized);
			if (count($path_parts) < 2) {
				continue; // File is in root, not in a folder.
			}

			// Remove first component (folder name).
			$path_after_first = implode('/', array_slice($path_parts, 1));

			// Check if any added file has the same path after first component.
			foreach ($added_files as $added_path) {
				if (in_array($added_path, $matched_added, true)) {
					continue; // Already matched.
				}

				// Normalize path separators.
				$added_path_normalized = str_replace('\\', '/', $added_path);

				$added_parts = explode('/', $added_path_normalized);
				if (count($added_parts) < 2) {
					continue; // File is in root, not in a folder.
				}

				$added_path_after_first = implode('/', array_slice($added_parts, 1));

				// If paths after first component match, it's likely a folder rename.
				if ($path_after_first === $added_path_after_first) {
					$file1 = $files1[ $removed_path ];
					$file2 = $files2[ $added_path ];

					// Skip system files from renamed file detection.
					if (FileUtils::isSystemFile($file1) || FileUtils::isSystemFile($file2)) {
						continue;
					}

					// Check if file should be ignored from diff.
					$should_ignore = false;
					if (FileUtils::shouldIgnoreFile($file1, $this->ignored_extensions) || FileUtils::shouldIgnoreFile($file2, $this->ignored_extensions)) {
						$should_ignore = true;
					}

					if (! $should_ignore) {
						// Compare content.
						$content1 = FileUtils::readFileAsUtf8($file1);
						$content2 = FileUtils::readFileAsUtf8($file2);

						if (false === $content1 || false === $content2) {
							// Skip files that can't be read.
							continue;
						}

						if ($content1 !== $content2) {
							// File was renamed and has content differences.
							$diff_html      = DiffHelper::calculate($content1, $content2, 'Inline');
							$stats          = DiffHelper::getStatistics();
							$lines_added   += (int) ($stats['inserted'] ?? 0);
							$lines_removed += (int) ($stats['deleted'] ?? 0);
							$renamed_diffs[] = [
								'old_path'  => $removed_path,
								'new_path'  => $added_path,
								'diff_html' => $diff_html,
							];
						}
					}

					// Mark as matched.
					$matched_removed[] = $removed_path;
					$matched_added[]   = $added_path;
					break; // Found match, move to next removed file.
				}
			}
		}

		// Remove matched files from added/removed lists.
		$removed_files = array_diff($removed_files, $matched_removed);
		$added_files   = array_diff($added_files, $matched_added);
		$removed_files = array_values($removed_files);
		$added_files   = array_values($added_files);

		// Add renamed file diffs to HTML parts.
		foreach ($renamed_diffs as $renamed_diff) {
			$file_id      = HtmlUtils::generateFileId($renamed_diff['new_path']);
			$diff_files[] = [
				'id'       => $file_id,
				'path'     => $renamed_diff['old_path'] . ' → ' . $renamed_diff['new_path'],
				'old_path' => $renamed_diff['old_path'],
				'new_path' => $renamed_diff['new_path'],
			];
			$html_parts[] = '<div class="file-diff renamed-file" id="' . htmlspecialchars($file_id, ENT_QUOTES, 'UTF-8') . '">';
			$html_parts[] = '<h2 class="file-name">';
			$html_parts[] = '<span class="file-rename-info">';
			$html_parts[] = '<span class="rename-old">' . htmlspecialchars($renamed_diff['old_path'], ENT_QUOTES, 'UTF-8') . '</span>';
			$html_parts[] = ' → ';
			$html_parts[] = '<span class="rename-new">' . htmlspecialchars($renamed_diff['new_path'], ENT_QUOTES, 'UTF-8') . '</span>';
			$html_parts[] = '</span>';
			$html_parts[] = '</h2>';
			$html_parts[] = $renamed_diff['diff_html'];
			$html_parts[] = '</div>';
		}

		// Build summary section for added/removed files.
		$summary_parts = [];
		if (! empty($added_files) || ! empty($removed_files)) {
			$summary_parts[] = '<div class="file-summary">';
			if (! empty($removed_files)) {
				$summary_parts[] = '<div class="summary-section">';
				$summary_parts[] = '<h3 class="summary-title removed">Removed Files (' . count($removed_files) . ')</h3>';
				$summary_parts[] = '<ul class="file-list removed">';
				foreach ($removed_files as $file) {
					// Check if this file has a corresponding diff.
					$file_id = HtmlUtils::findDiffIdForFile($file, $diff_files);
					if ($file_id) {
						$summary_parts[] = '<li><a href="#' . htmlspecialchars($file_id, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($file, ENT_QUOTES, 'UTF-8') . '</a></li>';
					} else {
						$summary_parts[] = '<li>' . htmlspecialchars($file, ENT_QUOTES, 'UTF-8') . '</li>';
					}
				}
				$summary_parts[] = '</ul>';
				$summary_parts[] = '</div>';
			}
			if (! empty($added_files)) {
				$summary_parts[] = '<div class="summary-section">';
				$summary_parts[] = '<h3 class="summary-title added">Added Files (' . count($added_files) . ')</h3>';
				$summary_parts[] = '<ul class="file-list added">';
				foreach ($added_files as $file) {
					// Check if this file has a corresponding diff.
					$file_id = HtmlUtils::findDiffIdForFile($file, $diff_files);
					if ($file_id) {
						$summary_parts[] = '<li><a href="#' . htmlspecialchars($file_id, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($file, ENT_QUOTES, 'UTF-8') . '</a></li>';
					} else {
						$summary_parts[] = '<li>' . htmlspecialchars($file, ENT_QUOTES, 'UTF-8') . '</li>';
					}
				}
				$summary_parts[] = '</ul>';
				$summary_parts[] = '</div>';
			}
			$summary_parts[] = '</div>';
		}

		$stats = [
			'files_modified' => count($diff_files),
			'files_added'    => count($added_files),
			'files_removed'  => count($removed_files),
			'lines_added'    => $lines_added,
			'lines_removed'  => $lines_removed,
		];

		// Generate complete HTML document.
		$html_content = HtmlUtils::buildHtmlDocument($summary_parts, $html_parts, $diff_files, $stats, $label);

		// Save HTML file.
		$html_filename = 'difftor-' . date('Y-m-d-His') . '-' . uniqid() . '.html';
		$html_file     = $cache_dir . $html_filename;
		if (false === file_put_contents($html_file, $html_content)) {
			throw new DifftorException(sprintf('Failed to write output file: %s', $html_file));
		}

		return $html_file;
	}
}
