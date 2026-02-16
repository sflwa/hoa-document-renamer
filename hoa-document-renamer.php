<?php
/**
 * Plugin Name: HOA Document Auto-Renamer
 * Plugin URI:  https://philiplevine.com/
 * Description: v1.6 - Annual vs Monthly logic, Audit year-end forcing, and Keyword exclusion.
 * Version:     1.6.0
 * Author:      Philip Levine
 * Author URI:  https://philiplevine.com/
 * License:     GPL2
 * Text Domain: hoa-renamer
 * PHP Version: 8.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HOA_Document_Renamer {

	private string $prefix = 'fs_hoa_';

	public function __construct() {
		add_action( 'admin_menu', [ $this, 'add_settings_page' ] );
		add_action( 'admin_init', [ $this, 'register_settings' ] );
		add_action( $this->prefix . 'daily_scan', [ $this, 'run_scan' ] );
		
		if ( ! wp_next_scheduled( $this->prefix . 'daily_scan' ) ) {
			wp_schedule_event( time(), 'daily', $this->prefix . 'daily_scan' );
		}
	}

	public function add_settings_page(): void {
		add_management_page( 'HOA Doc Renamer', 'HOA Doc Renamer', 'manage_options', 'hoa-doc-renamer', [ $this, 'render_settings_page' ] );
	}

	public function register_settings(): void {
		register_setting( $this->prefix . 'settings_group', $this->prefix . 'paths' );
		register_setting( $this->prefix . 'settings_group', $this->prefix . 'dry_run' );
	}

	public function render_settings_page(): void {
		$paths = get_option( $this->prefix . 'paths', [
			'minutes'    => 'owners-portal/Minutes',
			'notices'    => 'owners-portal/Notices',
			'financials' => 'owners-portal/Financials',
		] );
		$dry_run = get_option( $this->prefix . 'dry_run', '1' );

		?>
		<div class="wrap">
			<h1>HOA Document Auto-Renamer (v1.6)</h1>
			<form method="post" action="options.php">
				<?php settings_fields( $this->prefix . 'settings_group' ); ?>
				<table class="form-table">
					<tr>
						<th>Simulation Mode</th>
						<td><input type="checkbox" name="<?php echo esc_attr( $this->prefix ); ?>dry_run" value="1" <?php checked( $dry_run, '1' ); ?> /></td>
					</tr>
					<?php foreach ( $paths as $key => $val ) : ?>
					<tr>
						<th><?php echo ucfirst( $key ); ?> Path</th>
						<td><input type="text" name="<?php echo $this->prefix; ?>paths[<?php echo $key; ?>]" value="<?php echo esc_attr( $val ); ?>" class="regular-text" /></td>
					</tr>
					<?php endforeach; ?>
				</table>
				<?php submit_button(); ?>
			</form>

			<hr>
			<h2>Run Processor</h2>
			<form method="get" action="<?php echo admin_url( 'tools.php' ); ?>">
				<input type="hidden" name="page" value="hoa-doc-renamer" />
				<?php wp_nonce_field( 'hoa_scan_action', 'hoa_nonce' ); ?>
				<input type="submit" name="run_scan_now" class="button button-primary" value="Run Scan & Preview" />
			</form>

			<?php
			if ( isset( $_GET['run_scan_now'] ) && check_admin_referer( 'hoa_scan_action', 'hoa_nonce' ) ) {
				$this->process_and_display_results();
			}
			?>
		</div>
		<?php
	}

	private function process_and_display_results(): void {
		$data = $this->run_scan();
		echo '<h3>Results:</h3><table class="widefat fixed striped"><thead><tr><th>Original File</th><th>New Name</th><th>Status</th></tr></thead><tbody>';
		foreach ( $data['log'] as $res ) {
			echo "<tr><td>{$res['old']}</td><td><code>{$res['new']}</code></td><td>{$res['msg']}</td></tr>";
		}
		if ( empty( $data['log'] ) ) echo '<tr><td colspan="3">No files changed or all files ignored.</td></tr>';
		echo '</tbody></table>';
	}

	public function run_scan(): array {
		$upload_dir = wp_upload_dir();
		$base_path   = trailingslashit( $upload_dir['basedir'] );
		$paths       = get_option( $this->prefix . 'paths', [] );
		$dry_run     = get_option( $this->prefix . 'dry_run', '0' );
		
		$log = []; $debug = [];
		$skip_keywords = ['reserve study', 'bylaws', 'articles', 'rules'];

		foreach ( $paths as $type => $subpath ) {
			$full_path = $base_path . untrailingslashit( ltrim( $subpath, '/' ) );
			if ( ! is_dir( $full_path ) ) continue;

			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $full_path, RecursiveDirectoryIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( strtolower( $file->getExtension() ) !== 'pdf' ) continue;
				$filename = $file->getBasename();
				
				// 1. Check Skip Keywords
				foreach ($skip_keywords as $skip) {
					if (stripos($filename, $skip) !== false) continue 2;
				}

				// 2. Already Formatted?
				if ( preg_match( '/^\d{4}-\d{2}-\d{2}/', $filename ) ) continue;
				if ( preg_match( '/^\d{4}-(annual|budget)/', $filename ) ) continue;

				// 3. Process Date
				$processed = $this->parse_hoa_logic( $file->getPathname(), $type );
				if ( ! $processed ) continue;

				$new_name = strtolower( $processed . '.pdf' );
				$new_path = trailingslashit( $file->getPath() ) . $new_name;

				// Handle Collisions
				$counter = 1;
				while ( file_exists( $new_path ) ) {
					$new_name = strtolower( $processed . '-' . $counter . '.pdf' );
					$new_path = trailingslashit( $file->getPath() ) . $new_name;
					$counter++;
				}

				if ( ! $dry_run ) { rename( $file->getPathname(), $new_path ); }
				$log[] = [ 'old' => $filename, 'new' => $new_name, 'msg' => $dry_run ? 'Simulated' : 'Renamed' ];
			}
		}
		return [ 'log' => $log, 'debug' => $debug ];
	}

	private function parse_hoa_logic( string $filepath, string $type ): string|false {
		$filename = pathinfo( $filepath, PATHINFO_FILENAME );
		$parent   = basename( dirname( $filepath ) ); 
		
		// 1. Year Extraction (Strict 4-digit check)
		$year = preg_match( '/\b(20\d{2})\b/', $filename, $m ) ? $m[1] : ( preg_match( '/^\d{4}$/', $parent ) ? $parent : date('Y') );
		
		// 2. Special Case: Annual/Budget (Yearly only)
		if (stripos($filename, 'annual') !== false || stripos($filename, 'budget') !== false) {
			$suffix = (stripos($filename, 'annual') !== false) ? 'annual' : 'budget';
			return "{$year}-{$type}-{$suffix}";
		}

		// 3. Special Case: Audit (Force Year-End)
		if (stripos($filename, 'audit') !== false) {
			return "{$year}-12-31-{$type}-audit";
		}

		// 4. Monthly Logic
		$months = ['jan','feb','mar','apr','may','jun','jul','aug','sep','oct','nov','dec'];
		$found_month = '01';
		foreach ( $months as $i => $m_name ) {
			if ( stripos( $filename, $m_name ) !== false ) {
				$found_month = str_pad( $i + 1, 2, '0', STR_PAD_LEFT );
				break;
			}
		}
		// Numerical month fallback (2025-04)
		if ( $found_month === '01' && preg_match( '/(?<!\d)(0[1-9]|1[0-2])(?!\d)/', str_replace($year, '', $filename), $m ) ) {
			$found_month = $m[1];
		}

		if ( $type === 'financials' ) {
			$day = date( 't', strtotime( "$year-$found_month-01" ) );
		} else {
			$day = preg_match( '/(?<!\d)([0-2][0-9]|3[01])(?!\d)/', str_replace([$year, $found_month], '', $filename), $m ) ? $m[1] : '01';
		}

		return "$year-$found_month-$day-$type";
	}
}
new HOA_Document_Renamer();
