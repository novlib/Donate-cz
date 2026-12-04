<?php
/**
 * @license LGPL-2.1
 *
 * Modified using {@see https://github.com/BrianHenryIE/strauss}.
 */
namespace DonateCZ\Vendor\Dompdf\Css\Content;

abstract class ContentPart
{
    public function equals(self $other): bool
    {
        return $other instanceof static;
    }
}
