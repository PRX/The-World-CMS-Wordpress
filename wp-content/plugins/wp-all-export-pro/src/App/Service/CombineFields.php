<?php

namespace Wpae\App\Service;


use Wpae\App\Service\SnippetParser;

class CombineFields {
	const DOUBLEQUOTES = "**DOUBLEQUOTES**";

	/** @var  SnippetParser */
	private $snippetParser;

	public function __construct() {
		$this->snippetParser = new SnippetParser();
	}

	/**
	 * @param array $article
	 * @param string $function
	 * @param array $bound Receives the values the returned source reads as $wpae_bound[n].
	 *
	 * @return string
	 */
	private static function bindPlaceholders( $article, $function, &$bound ) {
		$bound = array();

		$function = preg_replace_callback(
			'/{([^}]*)}/',
			function ( $matches ) use ( $article, &$bound ) {
				$key = $matches[1];
				if ( isset( $article[ $key ] ) ) {
					// For non-string values the data could be serialized so we need to unserialize it before passing it to the function.
					$value = FieldValue::unserialize( html_entity_decode( $article[ $key ] ) );
				} else {
					$key   = preg_replace( '/\s\(.*\)/', '', $key );
					$value = isset( $article[ $key ] ) ? $article[ $key ] : '';
				}
				$bound[] = $value;

				return \wp_all_export_bound_placeholder( count( $bound ) - 1 );
			},
			$function
		);

		return \wp_all_export_bind_eval_values( $function, array(), false );
	}

	/**
	 * @param string $articles
	 * @param bool $processSingleArticle
	 * @param bool $singleFieldValue
	 *
	 * @return string
	 * @internal param $snippetParser
	 */
	public static function prepareMultipleFieldsValue( &$articles = '', $processSingleArticle = false, $singleFieldValue = false, $preview = false ) {
		$exportOptions = \XmlExportEngine::$exportOptions;
		$combineFields = new CombineFields();

		// Process all available articles.
		if ( $processSingleArticle === false ) {
			if ( isset( $exportOptions['cc_combine_multiple_fields'] ) && is_array( $exportOptions['cc_combine_multiple_fields'] ) ) {
				foreach ( $exportOptions['cc_combine_multiple_fields'] as $ID => $value ) {
					if ( $value ) {
						$label = $exportOptions['cc_name'][ $ID ];
						foreach ( $articles as $articleKey => $article ) {
							$multipleFieldsValue = $exportOptions['cc_combine_multiple_fields_value'][ $ID ];

							$multipleFieldsValue = self::parseFunctionsWithValues( $multipleFieldsValue, $combineFields, $article );

							if($preview) {
								$multipleFieldsValue = trim(preg_replace('~[\r\n]+~', ' ', htmlspecialchars($multipleFieldsValue)));
							}

							$articles[ $articleKey ][ $label ] = $multipleFieldsValue;

						}
					}
				}
			}
		} else {
			// Process only the single article requested.
			$multipleFieldsValue = self::parseFunctionsWithValues( $singleFieldValue, $combineFields, $articles );

			if($preview) {
				$multipleFieldsValue = trim(preg_replace('~[\r\n]+~', ' ', htmlspecialchars($multipleFieldsValue)));
			}

			return $multipleFieldsValue;
		}

		// Return something to indicate completion.
		return true;
	}

	/**
	 * @param $multipleFieldsValue
	 * @param $combineFields
	 * @param $article
	 *
	 * @return array|string|string[]
	 */
	private static function parseFunctionsWithValues( $multipleFieldsValue, $combineFields, $article ) {
		// The functions MUST be parsed before the placeholders are replaced with values to prevent RCE vulnerabilities.
		$multipleFieldsValue = html_entity_decode( $multipleFieldsValue );
		$functions           = $combineFields->snippetParser->parseFunctions( $multipleFieldsValue );

		foreach ( $functions as $functionKey => $function ) {
			if ( ! empty( $function ) ) {

				$originalFunction = $function;

				// Text in brackets that is not a call stays as written, as it did when its eval failed.
				if ( ! PhpGate::isAllowed() ) {
					if ( PhpGate::isCall( $function ) ) {
						PhpGate::requireAllowed();
					}
					continue;
				}

				$function = self::bindPlaceholders( $article, $function, $wpae_bound );

				try {
					$multipleFieldsValue = str_replace( '[' . $originalFunction . ']', eval( 'return ' . $function . ';' ), $multipleFieldsValue );
				} catch ( \Throwable $e ) {
					// If WP_DEBUG is true then log the errors. Otherwise just ignore them as it's probably just exported data related.
					if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						$identifier = date( 'Y-m-d H:i:s' ) . ' WP All Export user provided function failure: ';
						error_log( $identifier . $e->getMessage() );
						error_log( $identifier . $e->getTraceAsString() );
						// Export the error to simplify locating the issue.
						$multipleFieldsValue = $identifier . $e->getMessage();
					}
				}
			}
		}

		foreach ( $article as $tmpArticleKey => $vl ) {
			$multipleFieldsValue = str_replace( '{' . $tmpArticleKey . '}', str_replace( self::DOUBLEQUOTES, "\"", $vl ), $multipleFieldsValue );
		}

		$snippets = $combineFields->snippetParser->parseSnippets( $multipleFieldsValue );

		// Replace empty snippets with empty string
		foreach ( $snippets as $snippet ) {
			$multipleFieldsValue = str_replace( '{' . $snippet . '}', '', $multipleFieldsValue );
		}

		return $multipleFieldsValue;
	}
}