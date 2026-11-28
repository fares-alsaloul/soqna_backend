<?php

namespace Modules\Reviews\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Support\ProductCacheVersion;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\OrderItem;
use Modules\Reviews\Enums\ProductReviewStatus as Status;
use Modules\Reviews\Models\ProductReview;

/**
 * Product reviews (P19, D-51, D-132 to D-135).
 *
 * - Only a real buyer: the line belongs to their own delivered order and was not fully returned. One review per
 *   line (unique order_item_id); posting again edits it. Visible at once, no prior moderation (D-51).
 * - Plain text only: tags are stripped on input; apps show it as text (D-135).
 * - Users never delete; staff hide (batch 2). Editing a hidden review keeps it hidden.
 * - The product's average and count come from visible reviews, cached per product version (D-133).
 */
class ReviewService
{
    /** @return array{review: ProductReview, created: bool} */
    public function upsert(int $orderItemId, User $user, int $rating, ?string $comment): array
    {
        $item = OrderItem::query()->with('order:id,user_id,status')->find($orderItemId);
        // Another customer's line is "not found", never "forbidden" (no IDOR hint).
        if ($item === null || $item->order === null || $item->order->user_id !== $user->id) {
            throw ApiException::fromCode(ErrorCode::NotFound);
        }
        if ($item->order->status !== OrderStatus::Delivered || $item->returned_quantity >= $item->quantity) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'reviews.not_reviewable');
        }
        if ($rating < 1 || $rating > 5) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['rating' => [__('reviews.rating_range')]]);
        }
        $clean = self::clean($comment);

        $result = DB::transaction(function () use ($item, $user, $rating, $clean): array {
            $review = ProductReview::query()->where('order_item_id', $item->id)->lockForUpdate()->first();
            $created = $review === null;
            $review ??= new ProductReview;
            $review->forceFill(array_merge(
                ['product_id' => $item->product_id, 'user_id' => $user->id, 'order_item_id' => $item->id, 'rating' => $rating, 'comment' => $clean],
                $created ? ['status' => Status::Visible] : [], // an edit never unhides
            ))->save();

            return ['review' => $review, 'created' => $created];
        });

        ProductCacheVersion::bump($item->product_id);

        return $result;
    }

    /** @return array{average: ?string, count: int} visible reviews only */
    public function summary(int $productId): array
    {
        return Cache::remember("reviews.rating.{$productId}.v".ProductCacheVersion::get($productId), now()->addHour(), function () use ($productId): array {
            $row = DB::table('product_reviews')->where('product_id', $productId)->where('status', Status::Visible->value)
                ->selectRaw('COUNT(*) as c, AVG(rating) as a')->first();
            $count = (int) ($row->c ?? 0);

            return ['average' => $count === 0 ? null : number_format((float) $row->a, 1, '.', ''), 'count' => $count];
        });
    }

    /**
     * The rating of a product loaded by the public catalog query (rating_average and rating_count selected with it,
     * no extra query); otherwise the cached summary.
     *
     * @return array{average: ?string, count: int}
     */
    public function forProduct(Model $product): array
    {
        if (array_key_exists('rating_count', $product->getAttributes())) {
            $count = (int) $product->getAttribute('rating_count');

            return ['average' => $count === 0 ? null : number_format((float) $product->getAttribute('rating_average'), 1, '.', ''), 'count' => $count];
        }

        return $this->summary((int) $product->getKey());
    }

    /** D-135: plain text, no markup, no control characters; empty becomes null. */
    public static function clean(?string $text, int $max = 2000): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /** D-134: the first name only. */
    public static function displayName(?string $name): string
    {
        $first = trim((string) strtok(trim((string) $name), ' '));

        return $first === '' ? '—' : $first;
    }
}
