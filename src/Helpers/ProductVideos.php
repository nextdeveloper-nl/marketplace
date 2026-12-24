<?php

namespace NextDeveloper\Marketplace\Helpers;

/**
 * Product video links (leo4#1583). Pure: turns a YouTube or Vimeo address into the provider, the video id and the
 * addresses a page needs (canonical watch link, embed link, thumbnail). Anything else is not a video link.
 */
class ProductVideos
{
    public const YOUTUBE = 'youtube';

    public const VIMEO = 'vimeo';

    /** @var array<int, string> */
    public const PROVIDERS = [self::YOUTUBE, self::VIMEO];

    private const YOUTUBE_HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com', 'youtu.be'];

    private const VIMEO_HOSTS = ['vimeo.com', 'www.vimeo.com', 'player.vimeo.com'];

    /**
     * @return array{provider: string, video_id: string, url: string, embed_url: string, thumbnail_url: string|null}|null
     */
    public static function parse(mixed $url): ?array
    {
        if (! is_string($url)) {
            return null;
        }

        $url = trim($url);

        if ($url === '' || strlen($url) > 2048) {
            return null;
        }

        if (! preg_match('~^https?://~i', $url)) {
            $url = 'https://'.$url;
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        parse_str((string) ($parts['query'] ?? ''), $query);

        if (in_array($host, self::YOUTUBE_HOSTS, true)) {
            return self::youtube(self::youtubeId($host, $path, $query));
        }

        if (in_array($host, self::VIMEO_HOSTS, true)) {
            return self::vimeo($path, $query);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private static function youtubeId(string $host, string $path, array $query): ?string
    {
        if ($host === 'youtu.be') {
            $candidate = explode('/', trim($path, '/'))[0] ?? '';
        } elseif (preg_match('~^/(?:embed|shorts|live|v)/([^/?#]+)~', $path, $m)) {
            $candidate = $m[1];
        } elseif (rtrim($path, '/') === '/watch') {
            $candidate = is_string($query['v'] ?? null) ? $query['v'] : '';
        } else {
            return null;
        }

        return preg_match('/\A[A-Za-z0-9_-]{11}\z/', $candidate) ? $candidate : null;
    }

    /**
     * @return array{provider: string, video_id: string, url: string, embed_url: string, thumbnail_url: string|null}|null
     */
    private static function youtube(?string $id): ?array
    {
        if (! $id) {
            return null;
        }

        return [
            'provider' => self::YOUTUBE,
            'video_id' => $id,
            'url' => 'https://www.youtube.com/watch?v='.$id,
            'embed_url' => 'https://www.youtube-nocookie.com/embed/'.$id,
            'thumbnail_url' => 'https://i.ytimg.com/vi/'.$id.'/hqdefault.jpg',
        ];
    }

    /**
     * vimeo.com/{id}, vimeo.com/{id}/{hash} (unlisted), vimeo.com/channels/{name}/{id}, vimeo.com/groups/{name}/videos/{id},
     * player.vimeo.com/video/{id}?h={hash}. The thumbnail needs Vimeo's API, so it is left empty.
     *
     * @param  array<string, mixed>  $query
     * @return array{provider: string, video_id: string, url: string, embed_url: string, thumbnail_url: null}|null
     */
    private static function vimeo(string $path, array $query): ?array
    {
        $segments = array_values(array_filter(explode('/', $path), fn ($s) => $s !== ''));
        $id = null;
        $hash = null;

        foreach ($segments as $i => $segment) {
            if (preg_match('/\A\d{1,12}\z/', $segment)) {
                $id = $segment;
                $next = $segments[$i + 1] ?? null;
                if (is_string($next) && preg_match('/\A[0-9a-f]{6,20}\z/i', $next)) {
                    $hash = $next;
                }
                break;
            }
        }

        if (! $id) {
            return null;
        }

        if (! $hash && is_string($query['h'] ?? null) && preg_match('/\A[0-9a-f]{6,20}\z/i', $query['h'])) {
            $hash = $query['h'];
        }

        return [
            'provider' => self::VIMEO,
            'video_id' => $id,
            'url' => 'https://vimeo.com/'.$id.($hash ? '/'.$hash : ''),
            'embed_url' => 'https://player.vimeo.com/video/'.$id.($hash ? '?h='.$hash : ''),
            'thumbnail_url' => null,
        ];
    }
}
