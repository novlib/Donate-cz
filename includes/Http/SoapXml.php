<?php
/**
 * Minimal, hardened SOAP XML handling without ext-soap.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Builds SOAP envelopes and reads values from responses (spec 23.1, XXE).
 *
 * Responses are parsed with DOMDocument without network access and without
 * entity substitution; any document type declaration is refused before
 * parsing, so external entities and entity expansion cannot happen.
 */
final class SoapXml {

	public const MAX_BYTES = 262144;

	/**
	 * Envelope with one operation and one request element of simple fields.
	 *
	 * @param string                $operation Operation element (namespace prefix v1).
	 * @param string                $request   Request element (prefix v1).
	 * @param array<string, string> $fields    Field values (prefix type), in order.
	 * @param string                $ns_v1     Operation namespace.
	 * @param string                $ns_type   Type namespace.
	 */
	public static function envelope( string $operation, string $request, array $fields, string $ns_v1, string $ns_type ): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>'
			. '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:v1="' . self::escape( $ns_v1 ) . '" xmlns:type="' . self::escape( $ns_type ) . '">'
			. '<soapenv:Header/><soapenv:Body><v1:' . $operation . '><v1:' . $request . '>';
		foreach ( $fields as $name => $value ) {
			$xml .= '<type:' . $name . '>' . self::escape( $value ) . '</type:' . $name . '>';
		}
		return $xml . '</v1:' . $request . '></v1:' . $operation . '></soapenv:Body></soapenv:Envelope>';
	}

	/**
	 * Parses a response; null when it is not safe, well-formed XML.
	 *
	 * @param string $xml Response body.
	 */
	public static function parse( string $xml ): ?\DOMDocument {
		if ( '' === trim( $xml ) || strlen( $xml ) > self::MAX_BYTES || 1 === preg_match( '/<!DOCTYPE|<!ENTITY/i', $xml ) ) {
			return null;
		}
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $document->loadXML( $xml, LIBXML_NONET | LIBXML_NOCDATA );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return false === $loaded || null !== $document->doctype ? null : $document;
	}

	/**
	 * Text of the first element with a local name inside an element with a
	 * local name (namespace prefixes vary between responses), or null.
	 *
	 * @param \DOMDocument $document Document.
	 * @param string       $ancestor Ancestor local name ('' for anywhere).
	 * @param string       $name     Element local name.
	 */
	public static function value( \DOMDocument $document, string $ancestor, string $name ): ?string {
		$xpath = new \DOMXPath( $document );
		$query = ( '' === $ancestor ? '//' : '//*[local-name()="' . $ancestor . '"]//' ) . '*[local-name()="' . $name . '"]';
		$nodes = $xpath->query( $query );
		if ( false === $nodes || 0 === $nodes->length ) {
			return null;
		}
		$node = $nodes->item( 0 );
		return null === $node ? null : trim( $node->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
	}

	/**
	 * XML text escaping.
	 *
	 * @param string $value Value.
	 */
	private static function escape( string $value ): string {
		return htmlspecialchars( $value, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}
}
