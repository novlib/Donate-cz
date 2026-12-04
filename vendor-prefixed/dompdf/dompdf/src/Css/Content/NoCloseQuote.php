<?php
/**
 * @license LGPL-2.1
 *
 * Modified using {@see https://github.com/BrianHenryIE/strauss}.
 */
namespace DonateCZ\Vendor\Dompdf\Css\Content;

final class NoCloseQuote extends ContentPart
{
    public function __toString(): string
    {
        return "no-close-quote";
    }
}
