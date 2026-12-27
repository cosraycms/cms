<?php

declare(strict_types=1);

namespace Cosray\Exception;

/** Code asked for the HTTP request where none is handled, as in a command or a job. */
final class RequestUnavailable extends RuntimeException {}
