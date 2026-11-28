<?php

namespace Modules\Notifications\Push;

use RuntimeException;

/** A push that may succeed later (429, 5xx, network): the job retries with backoff. */
class PushTemporaryFailure extends RuntimeException {}
