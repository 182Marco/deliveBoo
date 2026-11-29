<?php

namespace App\Plates;

use RuntimeException;

// Options that the plate does not offer (an ingredient that cannot be left out, an extra of another
// plate, too many portions of an extra): refused by the cart (422) and by POST /api/orders (errors.plates).
class InvalidPlateOptions extends RuntimeException
{
}
