<?php
/**
 * Supply-chain checks for GitHub Actions workflows.
 *
 * Threat model 23.1: compromise of the supply chain and the update path
 * (spec 22.2 "Zásady bezpečnosti workflow" and 23.9).
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkflowSecurityTest extends TestCase {

	/**
	 * @return array<string, array{string}>
	 */
	public static function workflow_provider(): array {
		$files = glob( dirname( __DIR__, 2 ) . '/.github/workflows/*.yml' );
		$data  = array();
		foreach ( false === $files ? array() : $files as $file ) {
			$data[ basename( $file ) ] = array( $file );
		}
		return $data;
	}

	public function test_required_workflows_exist(): void {
		$names = array_keys( self::workflow_provider() );
		foreach ( array( 'ci.yml', 'security.yml', 'release.yml' ) as $required ) {
			$this->assertContains( $required, $names );
		}
	}

	#[DataProvider( 'workflow_provider' )]
	public function test_every_action_is_pinned_to_a_commit_sha( string $file ): void {
		$content = $this->read( $file );
		preg_match_all( '/^\s*(?:-\s*)?uses:\s*(\S+)/m', $content, $matches );
		$this->assertNotEmpty( $matches[1] );

		foreach ( $matches[1] as $uses ) {
			if ( str_starts_with( $uses, './' ) ) {
				continue;
			}
			$this->assertMatchesRegularExpression( '/^[\w.-]+\/[\w.\/-]+@[0-9a-f]{40}$/', $uses, basename( $file ) . ': action not pinned to a full commit SHA: ' . $uses );
		}
	}

	#[DataProvider( 'workflow_provider' )]
	public function test_default_permissions_are_read_only( string $file ): void {
		$content = $this->read( $file );
		$this->assertMatchesRegularExpression( '/^permissions:\s*\n\s+contents:\s*read\s*$/m', $content, basename( $file ) . ' must declare top-level read-only permissions.' );
		$this->assertDoesNotMatchRegularExpression( '/^permissions:\s*(write-all|read-all)/m', $content );
	}

	#[DataProvider( 'workflow_provider' )]
	public function test_write_permissions_only_in_release_publish_job( string $file ): void {
		$content = $this->read( $file );
		preg_match_all( '/^\s+([\w-]+):\s*write\s*$/m', $content, $matches );

		$allowed = array(
			'ci.yml'       => array(),
			'security.yml' => array( 'security-events' ),
			'release.yml'  => array( 'contents', 'id-token', 'attestations' ),
		);
		$name    = basename( $file );
		$this->assertArrayHasKey( $name, $allowed, 'Add new workflows to the write-permission allow-list deliberately.' );
		foreach ( $matches[1] as $scope ) {
			$this->assertContains( $scope, $allowed[ $name ], $name . ' requests unexpected write permission: ' . $scope );
		}
	}

	#[DataProvider( 'workflow_provider' )]
	public function test_no_dangerous_patterns( string $file ): void {
		$content = $this->read( $file );
		$name    = basename( $file );

		$this->assertStringNotContainsString( 'pull_request_target', $content, $name . ': pull_request_target is forbidden.' );
		$this->assertDoesNotMatchRegularExpression( '/(curl|wget)[^\n|]*\|\s*(sudo\s+)?(ba|z)?sh\b/', $content, $name . ': piping downloads into a shell is forbidden.' );
		$this->assertDoesNotMatchRegularExpression( '/sslverify|--insecure|\bcurl\s+-k\b/', $content, $name . ': TLS verification must stay on.' );

		// Script injection: untrusted event data must never be expanded inside run: scripts.
		$this->assertDoesNotMatchRegularExpression(
			'/\$\{\{\s*github\.(event\.(pull_request|issue|comment|review|head_commit|commits|pages)|head_ref)/',
			$content,
			$name . ': untrusted github.event data used in an expression.'
		);
	}

	#[DataProvider( 'workflow_provider' )]
	public function test_checkouts_do_not_persist_credentials( string $file ): void {
		$content = $this->read( $file );
		$count   = preg_match_all( '/uses:\s*actions\/checkout@/', $content );
		$this->assertSame( $count, substr_count( $content, 'persist-credentials: false' ), basename( $file ) . ': every checkout needs persist-credentials: false.' );
	}

	#[DataProvider( 'workflow_provider' )]
	public function test_downloaded_tools_are_checksum_verified( string $file ): void {
		$content = $this->read( $file );
		preg_match_all( '/^\s+(?:- name: .*\n\s+)?run: \|\n((?:\s{10,}.*\n?)+)/m', $content, $blocks );
		foreach ( $blocks[1] as $block ) {
			// Requests to the job's own local web server download nothing.
			$remote = preg_replace( '/^.*curl\s[^\n]*http:\/\/127\.0\.0\.1:8080[^\n]*$/m', '', $block ) ?? $block;
			if ( preg_match( '/curl\s[^\n]*-[a-zA-Z]*[oO]/', $remote ) ) {
				$this->assertMatchesRegularExpression( '/sha(256|512)sum -c/', $block, basename( $file ) . ': downloaded file is not checksum verified.' );
			}
		}
	}

	public function test_release_signs_in_protected_environment_and_secret_stays_in_env(): void {
		$content = $this->read( dirname( __DIR__, 2 ) . '/.github/workflows/release.yml' );

		$this->assertMatchesRegularExpression( '/^\s+environment:\s*release\s*$/m', $content );
		$this->assertStringContainsString( 'DCZ_SIGNING_SECRET_KEY: ${{ secrets.DCZ_SIGNING_SECRET_KEY }}', $content );
		$this->assertSame( 1, substr_count( $content, 'secrets.DCZ_SIGNING_SECRET_KEY' ), 'The signing secret may be referenced only once.' );
		$this->assertStringContainsString( 'attest-build-provenance', $content );
		$this->assertStringContainsString( 'bin/check-version.php --tag=', $content );
		$this->assertStringContainsString( '.sha256', $content );
	}

	public function test_dependabot_covers_all_ecosystems(): void {
		$content = $this->read( dirname( __DIR__, 2 ) . '/.github/dependabot.yml' );
		foreach ( array( 'composer', 'npm', 'github-actions' ) as $ecosystem ) {
			$this->assertMatchesRegularExpression( '/package-ecosystem:\s*' . preg_quote( $ecosystem, '/' ) . '\s*$/m', $content );
		}
	}

	private function read( string $file ): string {
		$content = file_get_contents( $file );
		$this->assertIsString( $content );
		return str_replace( "\r\n", "\n", $content );
	}
}
