<?php

namespace NextDeveloper\Marketplace\Tests\Helpers;

use NextDeveloper\Marketplace\Helpers\ProductVideos;
use PHPUnit\Framework\TestCase;

/**
 * Product video links (leo4#1583): YouTube and Vimeo addresses in their common shapes. No database needed.
 */
class ProductVideosTest extends TestCase
{
    /**
     * @dataProvider youtubeLinks
     */
    public function test_youtube_links_in_every_common_shape(string $link): void
    {
        $video = ProductVideos::parse($link);

        $this->assertSame('youtube', $video['provider']);
        $this->assertSame('dQw4w9WgXcQ', $video['video_id']);
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $video['url']);
        $this->assertSame('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', $video['embed_url']);
        $this->assertSame('https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg', $video['thumbnail_url']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function youtubeLinks(): array
    {
        return [
            'watch' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'watch with list and time' => ['https://youtube.com/watch?list=PL1&v=dQw4w9WgXcQ&t=42s'],
            'mobile' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ'],
            'short link' => ['https://youtu.be/dQw4w9WgXcQ?si=abc'],
            'embed' => ['https://www.youtube.com/embed/dQw4w9WgXcQ'],
            'nocookie embed' => ['https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'],
            'shorts' => ['https://www.youtube.com/shorts/dQw4w9WgXcQ'],
            'no scheme' => ['youtube.com/watch?v=dQw4w9WgXcQ'],
        ];
    }

    public function test_vimeo_links_public_unlisted_and_player(): void
    {
        $this->assertSame(['vimeo', '76979871', 'https://vimeo.com/76979871', 'https://player.vimeo.com/video/76979871'], $this->shape(ProductVideos::parse('https://vimeo.com/76979871')));
        $this->assertSame(['vimeo', '76979871', 'https://vimeo.com/76979871', 'https://player.vimeo.com/video/76979871'], $this->shape(ProductVideos::parse('https://vimeo.com/channels/staffpicks/76979871')));
        $this->assertSame(['vimeo', '76979871', 'https://vimeo.com/76979871/abc123def4', 'https://player.vimeo.com/video/76979871?h=abc123def4'], $this->shape(ProductVideos::parse('https://vimeo.com/76979871/abc123def4')));
        $this->assertSame(['vimeo', '76979871', 'https://vimeo.com/76979871/abc123def4', 'https://player.vimeo.com/video/76979871?h=abc123def4'], $this->shape(ProductVideos::parse('https://player.vimeo.com/video/76979871?h=abc123def4')));
        $this->assertNull(ProductVideos::parse('https://vimeo.com/76979871')['thumbnail_url']);
    }

    public function test_anything_else_is_not_a_video_link(): void
    {
        foreach ([
            null, '', 'not a url', 'https://example.com/video.mp4', 'javascript:alert(1)', 'ftp://youtube.com/watch?v=dQw4w9WgXcQ',
            'https://www.youtube.com/watch?v=short', 'https://www.youtube.com/channel/UC123', 'https://youtube.com.evil.test/watch?v=dQw4w9WgXcQ',
            'https://vimeo.com/staffpicks', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ"><script>',
        ] as $link) {
            $this->assertNull(ProductVideos::parse($link), (string) $link);
        }
    }

    /**
     * @param  array<string, mixed>|null  $video
     * @return array<int, mixed>
     */
    private function shape(?array $video): array
    {
        return [$video['provider'], $video['video_id'], $video['url'], $video['embed_url']];
    }
}
