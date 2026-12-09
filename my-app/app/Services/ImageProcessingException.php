<?php

namespace App\Services;

use RuntimeException;

/** A user-facing reason an uploaded image couldn't be processed. */
class ImageProcessingException extends RuntimeException
{
}
