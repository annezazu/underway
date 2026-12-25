<?php
declare(strict_types=1);

namespace DraftSweeper\Drafts;

final class RecentTopicsProvider
{
    private const CACHE_KEY = 'draft_sweeper_recent_topics';
    private const CACHE_TTL = HOUR_IN_SECONDS;

    public function __construct(
        private readonly int $windowDays = 180,
    ) {
    }

    /** @return array<int, int> term ID => frequency */
    public function recentTermFrequencies(): array
    {
        $cached = get_transient(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        $args = [
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'date_query'     => [['after' => "-{$this->windowDays} days"]],
            'fields'         => 'ids',
            'posts_per_page' => 200,
            'no_found_rows'  => true,
        ];

        $query = new \WP_Query($args);
        $postIds = array_map('intval', $query->posts);

        // Load every post's category and tag relationships in one query,
        // instead of two term queries per post. Read with get_object_term_cache()
        // rather than get_the_terms(), which would load each full post object.
        update_object_term_cache($postIds, 'post');

        $freq = [];
        foreach ($postIds as $postId) {
            $cats = get_object_term_cache($postId, 'category');
            $tags = get_object_term_cache($postId, 'post_tag');
            $terms = array_merge(is_array($cats) ? $cats : [], is_array($tags) ? $tags : []);
            foreach ($terms as $term) {
                $id = (int) $term->term_id;
                $freq[$id] = ($freq[$id] ?? 0) + 1;
            }
        }

        set_transient(self::CACHE_KEY, $freq, self::CACHE_TTL);
        return $freq;
    }

    public static function flush(): void
    {
        delete_transient(self::CACHE_KEY);
    }
}
