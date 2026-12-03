<?php

namespace App\Carts;

use RuntimeException;

// A cart write refused for a business reason (other restaurant, plate not orderable, limits):
// Api\CartController answers with the HTTP status, the code and the current cart.
class CartException extends RuntimeException
{
    public const OTHER_RESTAURANT = 'other_restaurant';

    public const UNAVAILABLE = 'unavailable';

    public const NOT_ACCEPTING = 'not_accepting';

    public const TOO_MANY = 'too_many';

    // options the plate does not offer (.claude/plans/PIANO_PERSONALIZZAZIONE.md)
    public const BAD_OPTIONS = 'bad_options';

    // already config('cart.max_variants') customised versions of the plate in the cart
    public const TOO_MANY_VARIANTS = 'too_many_variants';

    // reorder (POST /api/cart/reorder/{order}): the bag holds dishes and the customer did not confirm the replace
    public const NOT_EMPTY = 'cart_not_empty';

    // reorder: none of the dishes of the order can be ordered any more
    public const NOTHING_LEFT = 'nothing_left';

    public function __construct(public readonly string $errorCode, public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
