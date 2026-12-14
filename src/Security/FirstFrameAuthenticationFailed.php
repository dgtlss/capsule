<?php

namespace Dgtlss\Capsule\Security;

/** No plaintext has been accepted, so a legacy credential can still be tried. */
final class FirstFrameAuthenticationFailed extends \RuntimeException
{
}
