<?php
/** Source-specific defensive update procedures for the newsroom. */
declare(strict_types=1);

namespace InfoSecNexus\Theme\Toolkit;

/** A version range alone cannot establish a fixed release or a command to run. */
final class Patch_Guide {
	/** Return an installation procedure only for a recognized distribution or release. */
	public static function for_item( array $item ): array {
		$key = $item['source_key'] ?? '';
		$title = (string) ( $item['title'] ?? '' );
		$vendor = strtolower( trim( (string) ( $item['vendor'] ?? '' ) ) );
		$product = (string) ( $item['product'] ?? '' );
		if ( 'apple' === $vendor && preg_match( '/^(?:Apple )?(?:iOS(?: and iPadOS)?|iPadOS)$/iD', $product ) ) {
			return array(
				'label' => 'iPhone and iPad',
				'url'   => 'https://support.apple.com/en-us/118575',
				'steps' => array(
					'Open Settings → General → About. Match the model and OS version to the Apple security notice for this issue.',
					'Back up the device, connect to power and join Wi-Fi. If the device is managed, check with your administrator about the update policy.',
					'Open Settings → General → Software Update and install the supported update that addresses the issue. If no matching release is available, check device eligibility with Apple or your administrator.',
					'After restart, check the version again in About and compare it with the applicable security release.',
				),
			);
		}
		if ( 'servicenow' === $vendor && preg_match( '/^(?:ServiceNow )?AI Platform$/iD', $product ) ) {
			return array(
				'label' => 'ServiceNow AI Platform',
				'url'   => 'https://support.servicenow.com/kb?id=kb_article_view&sysparm_article=KB2179089',
				'steps' => array(
					'In each instance, open System Diagnostics → Stats and record the build name and build tag. Compare that release family and patch with the advisory.',
					'For a hosted instance, check the patch history in Now Support. If the build already includes the fix, verify it and stop. Ask Support to confirm coverage if the build is unclear.',
					'If an update is required, test the approved target in a non-production instance before scheduling production. Self-hosted administrators should use the release-specific installation instructions from Support.',
					'Verify the new build and upgrade history. Test sign-in, custom workflows and integrations before closing the change.',
				),
			);
		}
		if ( 'ubuntu' === $key && preg_match( '/^USN-\d+-\d+\b/', $title, $notice ) ) {
			return array(
				'label' => 'Ubuntu packages',
				'url'   => 'https://ubuntu.com/server/docs/how-to/software/package-management/',
				'steps' => array(
					'Run cat /etc/os-release. Open ' . $notice[0] . ' and find that exact Ubuntu release. Check the listed binary package with apt policy followed by its package name.',
					'Back up the affected service. Run sudo apt update, then check the candidate version against the security notice for your release. Stop if no supported fix is available.',
					'Use sudo apt install --only-upgrade followed by the installed package names from the notice. Review the proposed changes before accepting.',
					'Restart affected services as directed. For a kernel update, schedule a reboot and check uname -r afterwards. Check the installed package version again and test the service.',
				),
			);
		}
		if ( 'chrome_security' === $key && preg_match( '/stable channel update for desktop/i', $title ) ) {
			return array(
				'label' => 'Chrome desktop',
				'url'   => 'https://support.google.com/chrome/answer/95414?hl=en',
				'steps' => array(
					'Check the operating system and channel in the release notice. Save work in all browser windows.',
					'On Windows or macOS, open Chrome → Help → About Google Chrome. Allow the update to download and select Relaunch when prompted.',
					'On Linux, use the system package manager to update the installed Google Chrome package, then restart Chrome.',
					'Reopen About Google Chrome and compare the running build with the listed release for your platform. Managed browsers may require an administrator rollout.',
				),
			);
		}
		if ( 'wordpress_security' === $key && preg_match( '/WordPress\s+\d+\.\d+/i', $title ) ) {
			return array(
				'label' => 'WordPress core',
				'url'   => 'https://wordpress.org/documentation/article/updating-wordpress/',
				'steps' => array(
					'Check the installed core release under Dashboard → Updates and compare it with the WordPress announcement.',
					'Back up both the database and files. Test the supported security update on a staging copy with the active theme and plugins.',
					'Use Dashboard → Updates to install the tested core update. Confirm the version, then check sign-in, public pages and forms.',
				),
			);
		}
		if ( 'msrc' === $key && preg_match( '/\bWindows\b/i', $title ) && ! preg_match( '/\b(Server|Office|Edge|Azure|Chromium|Visual Studio)\b/i', $title ) ) {
			return array(
				'label' => 'Windows 11',
				'url'   => 'https://support.microsoft.com/en-us/windows/deployment/updates-lifecycle/install-windows-updates',
				'steps' => array(
					'Run winver. Proceed only if the Microsoft advisory lists your Windows 11 build and an applicable Windows Update package. Note the KB number.',
					'Back up your work. On an unmanaged PC, open Settings → Windows Update → Check for updates. Install the applicable security update and restart if requested.',
					'Check Update history for the KB or its documented replacement. Confirm the new build with winver.',
				),
			);
		}
		foreach ( (array) ( $item['affected_versions'] ?? array() ) as $row ) {
			if ( 'GitHub Advisory Database' !== ( $row['source'] ?? '' ) || empty( $row['product'] ) || empty( $row['affected'] )
				|| ! preg_match( '/^v?\d[0-9a-z.+_-]*$/iD', (string) ( $row['fixed'] ?? '' ) ) ) {
				continue;
			}
			return array(
				'label' => 'Dependency update',
				'url'   => 'https://docs.github.com/en/code-security/concepts/supply-chain-security/dependabot-security-updates',
				'steps' => array(
					'Check the resolved dependency tree for ' . $row['product'] . '. This advisory row covers ' . $row['affected'] . '. Check other branches separately.',
					'The first patched version in this row is ' . $row['fixed'] . '. In a branch, select a compatible release outside all affected ranges. For a transitive dependency, update the parent that brings it in.',
					'Regenerate the lockfile where applicable. Review the dependency diff, run tests and deploy a rebuilt artifact. Confirm the deployed dependency tree no longer contains the affected version.',
				),
			);
		}
		return array();
	}

	/** Protect literal command flags from WordPress smart punctuation. */
	public static function step_html( string $step ): string {
		return (string) preg_replace(
			'~\b(cat /etc/os-release|apt policy|sudo apt update|sudo apt install --only-upgrade|uname -r|winver)\b~',
			'<code>$1</code>',
			esc_html( $step )
		);
	}

	/** Keep the advisory and the platform instructions independently attributable. */
	public static function render( array $item ): string {
		$guide = self::for_item( $item );
		if ( ! $guide ) {
			return '';
		}
		$html = '<p><strong>How to update · ' . esc_html( $guide['label'] ) . '</strong></p><ol>';
		foreach ( $guide['steps'] as $step ) {
			$html .= '<li>' . self::step_html( $step ) . '</li>';
		}
		return $html . '</ol><p><a href="' . esc_url( $guide['url'] ) . '" rel="noopener">Official update instructions</a></p>';
	}
}
