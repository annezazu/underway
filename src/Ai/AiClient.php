<?php
declare( strict_types=1 );

namespace Underway\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper around the WordPress AI Client fluent helper
 * `wp_ai_client_prompt( $prompt )->generate_text()` (WP 7.0+).
 *
 * Returns null when no AI is available or the call fails, so callers can fall
 * back to non-AI behavior.
 */
final class AiClient {

	/**
	 * Generate a short text completion.
	 *
	 * @param string              $prompt  Prompt text.
	 * @param array<string,mixed> $options Optional config. Supported: `max_tokens` (int), the cap on generated tokens.
	 * @return string|null Generated text, or null on failure / when no AI is available.
	 */
	public static function generate_text( string $prompt, array $options = [] ): ?string {
		if ( ! ProviderResolver::has_provider() || ! function_exists( 'wp_ai_client_prompt' ) ) {
			return null;
		}

		try {
			$builder = wp_ai_client_prompt( $prompt );
			// The builder proxies SDK methods through __call(), so method_exists() can't detect them.
			if ( isset( $options['max_tokens'] ) && (int) $options['max_tokens'] > 0 ) {
				$builder = $builder->using_max_tokens( (int) $options['max_tokens'] );
			}
			$result = $builder->generate_text();
		} catch ( \Throwable $e ) {
			error_log( '[Underway] wp_ai_client_prompt failed: ' . $e->getMessage() );
			return null;
		}

		if ( is_wp_error( $result ) ) {
			error_log( '[Underway] wp_ai_client_prompt failed: ' . $result->get_error_code() . ': ' . $result->get_error_message() );
			return null;
		}

		return self::extract_text( $result );
	}

	private static function extract_text( mixed $result ): ?string {
		if ( is_string( $result ) ) {
			$trimmed = trim( $result );
			return $trimmed === '' ? null : $trimmed;
		}
		if ( is_object( $result ) ) {
			foreach ( [ 'text', 'getText', 'toString', '__toString' ] as $accessor ) {
				if ( method_exists( $result, $accessor ) ) {
					$value = $result->{$accessor}();
					if ( is_string( $value ) && trim( $value ) !== '' ) {
						return trim( $value );
					}
				}
			}
			if ( isset( $result->text ) && is_string( $result->text ) ) {
				return trim( $result->text ) ?: null;
			}
		}
		if ( is_array( $result ) ) {
			$candidate = $result['text'] ?? $result['content'] ?? $result['output'] ?? null;
			if ( is_string( $candidate ) ) {
				return trim( $candidate ) ?: null;
			}
		}
		return null;
	}
}
