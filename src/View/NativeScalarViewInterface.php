<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\View;

/**
 * Opt in to the bundle's default scalar JSON representation. Only use for
 * data whose public fields are safe to expose without custom normalizers,
 * serializer context, access checks or redaction. Subclasses inherit this opt-in.
 */
interface NativeScalarViewInterface extends ViewInterface
{
}
