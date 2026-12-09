<?php

namespace App\Support;

use RuntimeException;

/**
 * A job was sent to the gateway, or may have been, but no answer came: the
 * connection dropped, reset or timed out after the request could have gone
 * out. The machine may have the job, so it isn't refused; its reports, or
 * the job going stale, settle it.
 */
final class DispatchUnconfirmed extends RuntimeException {}
