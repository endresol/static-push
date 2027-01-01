<?php
namespace NormadicStudio\StaticPush;

defined( 'ABSPATH' ) || exit;

/** Makes forms marked with data-static-form work on the published copy: reads their fields and points them at our Worker. */
final class Forms {
	const PATH   = '/static-push/form';
	const SCRIPT = '/static-push/form.js';
	const TAG    = '#<form\b(?=(?:"[^"]*"|\'[^\']*\'|[^>"\'])*\sdata-static-form\b)(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>#i';

	/** Forms only work where our Worker runs, and only when there is somewhere to send the message. */
	public static function on( array $state ): bool {
		return 'cloudflare' === $state['destination'] && '' !== $state['forms_to'] && '' !== $state['forms_from'];
	}

	private static function messages( string $lang ): array {
		return preg_match( '/^(?:nb|nn|no)\b/i', $lang )
			? array(
				'sending' => 'Sender ...',
				'success' => 'Takk! Meldingen er sendt.',
				'error'   => 'Meldingen ble ikke sendt. Prøv igjen litt senere.',
				'rate'    => 'Det kom mange meldinger på en gang. Vent et minutt og prøv igjen.',
				'check'   => 'Sjekk disse feltene:',
				'back'    => 'Tilbake til skjemaet',
			)
			: array(
				'sending' => 'Sending ...',
				'success' => 'Thank you! Your message has been sent.',
				'error'   => 'Your message was not sent. Please try again later.',
				'rate'    => 'Too many messages at once. Wait a minute and try again.',
				'check'   => 'Please check these fields:',
				'back'    => 'Back to the form',
			);
	}

	/** Rewrites the marked forms on a page. $found collects what the Worker needs to know: array( id => form ). */
	public static function connect( string $html, string $page, array &$found ): string {
		$lang = preg_match( '/<html\b[^>]*\slang=["\']([\w-]+)/i', $html, $m ) ? $m[1] : 'en';
		$any  = false;
		$html = preg_replace_callback(
			rtrim( self::TAG, 'i#' ) . '(.*?)</form\s*>#is',
			static function ( array $m ) use ( $page, $lang, &$found, &$any ) {
				$close = strlen( $m[0] ) - strlen( strrchr( $m[0], '<' ) );
				$inner = $m[1];
				$open  = substr( $m[0], 0, $close - strlen( $inner ) );
				$tag   = new \WP_HTML_Tag_Processor( $open );
				$tag->next_tag();
				$name     = $tag->get_attribute( 'data-static-form' );
				$messages = self::messages( $lang );
				foreach ( $messages as $key => $text ) {
					$own = $tag->get_attribute( "data-$key" );
					if ( is_string( $own ) && '' !== trim( $own ) ) {
						$messages[ $key ] = trim( $own );
					}
				}
				$form = array(
					'name'     => is_string( $name ) && '' !== trim( $name ) ? trim( $name ) : 'Form',
					'lang'     => $lang,
					'messages' => $messages,
					'fields'   => self::fields( $inner ),
				);
				$id   = substr( md5( wp_json_encode( $form ) ), 0, 12 );
				$any  = true;
				$found[ $id ] = $form + array( 'page' => $found[ $id ]['page'] ?? $page );
				$tag->set_attribute( 'action', self::PATH );
				$tag->set_attribute( 'method', 'post' );
				$tag->set_attribute( 'data-sending', $messages['sending'] );
				$tag->set_attribute( 'data-error', $messages['error'] );
				$tag->remove_attribute( 'enctype' );
				return $tag->get_updated_html()
					. '<input type="hidden" name="_form" value="' . $id . '"><input type="hidden" name="_page" value="' . esc_attr( $page ) . '">'
					. '<div style="position:absolute;left:-9999px" aria-hidden="true"><input type="text" name="_contact_url" tabindex="-1" autocomplete="off"></div>'
					. $inner . '</form>';
			},
			$html
		) ?? $html;
		if ( $any ) {
			$script = '<script src="' . self::SCRIPT . '?v=' . substr( md5_file( dirname( __DIR__ ) . '/assets/form.js' ), 0, 8 ) . '" defer></script>';
			$at     = strripos( $html, '</body>' );
			$html   = false === $at ? $html . $script : substr_replace( $html, $script, $at, 0 );
		}
		return $html;
	}

	/** The fields of a form with their labels, so the email reads well and the Worker can check what comes in. */
	private static function fields( string $inner ): array {
		$doc = new \DOMDocument();
		$old = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?><div>' . $inner . '</div>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $old );
		$xpath  = new \DOMXPath( $doc );
		$fields = array();
		foreach ( $xpath->query( '//input | //textarea | //select' ) as $node ) {
			$type = 'input' === $node->nodeName ? strtolower( $node->getAttribute( 'type' ) ?: 'text' ) : $node->nodeName;
			$name = $node->getAttribute( 'name' );
			if ( '' === $name || '_' === $name[0] || in_array( $type, array( 'submit', 'button', 'image', 'reset', 'file', 'password' ), true ) ) {
				continue;
			}
			$choice = in_array( $type, array( 'checkbox', 'radio' ), true );
			$label  = '';
			if ( $choice ) {
				$legend = $xpath->query( 'ancestor::fieldset[1]/legend', $node )->item( 0 );
				$label  = $legend ? self::text( $legend ) : '';
			}
			if ( '' === $label ) {
				$id   = $node->getAttribute( 'id' );
				$find = '' !== $id && ! str_contains( $id, '"' ) ? $xpath->query( '//label[@for="' . $id . '"]' )->item( 0 ) : null;
				$find = $find ?? $xpath->query( 'ancestor::label[1]', $node )->item( 0 );
				$label = $find ? self::text( $find ) : '';
			}
			if ( '' === $label ) {
				$label = $node->getAttribute( 'aria-label' ) ?: ( $node->getAttribute( 'placeholder' ) ?: $name );
			}
			$max   = (int) $node->getAttribute( 'maxlength' );
			$field = $fields[ $name ] ?? array(
				'name'     => $name,
				'label'    => $label,
				'type'     => $type,
				'required' => false,
				'multiple' => 'checkbox' === $type || $node->hasAttribute( 'multiple' ),
				'max'      => $max > 0 ? $max : 5000,
			);
			$field['required'] = $field['required'] || $node->hasAttribute( 'required' );
			if ( $choice ) {
				$field['options'][] = $node->hasAttribute( 'value' ) ? trim( $node->getAttribute( 'value' ) ) : 'on';
			} elseif ( 'select' === $type ) {
				foreach ( $xpath->query( './/option', $node ) as $option ) {
					$field['options'][] = trim( $option->hasAttribute( 'value' ) ? $option->getAttribute( 'value' ) : $option->textContent );
				}
			}
			$fields[ $name ] = $field;
		}
		return array_values( $fields );
	}

	/** A label's own words, without hints in nested elements such as "Optional". */
	private static function text( \DOMNode $node ): string {
		$own = '';
		foreach ( $node->childNodes as $child ) {
			$own .= XML_TEXT_NODE === $child->nodeType ? $child->textContent : '';
		}
		return trim( preg_replace( '/\s+/u', ' ', '' !== trim( $own ) ? $own : $node->textContent ) );
	}

	/** The Worker's two modules, and what it is connected to. */
	public static function worker( array $state ): array {
		$config = array(
			'path'  => self::PATH,
			'site'  => $state['address'],
			'name'  => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'to'    => $state['forms_to'],
			'from'  => $state['forms_from'],
			'forms' => $state['form_defs'],
		);
		return array(
			'modules'  => array(
				'form-worker.js' => file_get_contents( dirname( __DIR__ ) . '/assets/form-worker.js' ),
				'form-config.js' => 'export default ' . wp_json_encode( $config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ';',
			),
			'bindings' => array(
				array( 'type' => 'assets', 'name' => 'ASSETS' ),
				array( 'type' => 'send_email', 'name' => 'EMAIL', 'destination_address' => $state['forms_to'] ),
				// Five messages a minute from one address. The number only has to differ between Workers.
				array( 'type' => 'ratelimit', 'name' => 'LIMIT', 'namespace_id' => (string) ( 1 + crc32( $state['cf_worker'] ) % 2000000000 ), 'simple' => array( 'limit' => 5, 'period' => 60 ) ),
			),
		);
	}
}
