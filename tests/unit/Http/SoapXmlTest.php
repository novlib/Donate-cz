<?php
/**
 * SOAP parser for gateway add-ons (GP webpay): spec 23.1, XXE in SOAP
 * responses.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Http;

use DonateCZ\Http\SoapXml;
use DonateCZ\Tests\Support\WpTestCase;

final class SoapXmlTest extends WpTestCase {

	public function test_soap_parser_refuses_entities(): void {
		$this->assertNull( SoapXml::parse( '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><r>&x;</r>' ) );
		$this->assertNull( SoapXml::parse( '<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;">]><r>&lol2;</r>' ) );
		$this->assertNull( SoapXml::parse( '<r><unclosed></r>' ) );
		$this->assertNull( SoapXml::parse( '<r>' . str_repeat( ' ', SoapXml::MAX_BYTES ) . '</r>' ) );
		$document = SoapXml::parse( '<a xmlns:x="urn:x"><x:b><x:c> 5 </x:c></x:b></a>' );
		$this->assertNotNull( $document );
		$this->assertSame( '5', SoapXml::value( $document, 'b', 'c' ) );
		$this->assertStringContainsString( '<type:x>&lt;y&gt;&amp;</type:x>', SoapXml::envelope( 'op', 'req', array( 'x' => '<y>&' ), 'urn:a', 'urn:b' ) );
	}
}
