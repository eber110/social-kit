<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Tests\Unit;

use Eber110\SocialKit\Dto\SocialPost;
use Eber110\SocialKit\Exceptions\SocialAuthException;
use Eber110\SocialKit\Exceptions\SocialCapabilityException;
use Eber110\SocialKit\Exceptions\SocialSecurityException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Providers\BlueskyProvider;
use Eber110\SocialKit\Providers\GitHubProvider;
use Eber110\SocialKit\Providers\MastodonProvider;
use Eber110\SocialKit\Providers\OEmbedProvider;
use Eber110\SocialKit\Providers\RssFeedProvider;
use Eber110\SocialKit\Providers\TwitchProvider;
use Eber110\SocialKit\Providers\YouTubeProvider;
use Eber110\SocialKit\Security\DefaultUrlGuard;
use Eber110\SocialKit\SocialClient;
use Eber110\SocialKit\Support\SafeXmlParser;
use Eber110\SocialKit\Tests\Support\ArraySimpleCache;
use Eber110\SocialKit\Tests\Support\FrozenClock;
use Eber110\SocialKit\Tests\Support\MockPsrHttpClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * Pruebas unitarias 100% offline para los 7 proveedores públicos del Bloque 1 y SafeXmlParser.
 */
final class PublicProvidersTest extends TestCase
{
  /**
   * @return array{0: MockPsrHttpClient, 1: PsrHttpTransport, 2: SocialClient}
   */
  private function buildStack(): array
  {
    $mockHttp = new MockPsrHttpClient();
    $factory = new Psr17Factory();
    $clock = new FrozenClock("2026-12-27T15:00:00+00:00");
    $guard = new DefaultUrlGuard(static fn (string $host): array => ["93.184.216.34"]);

    $client = new SocialClient(
      httpClient: $mockHttp,
      requestFactory: $factory,
      streamFactory: $factory,
      cache: new ArraySimpleCache($clock),
      clock: $clock,
      urlGuard: $guard,
    );

    return [$mockHttp, $client->transport(), $client];
  }

  /**
   * @param array<string, mixed> $payload
   */
  private function jsonResponse(array $payload, int $status = 200): Response
  {
    return new Response(
      $status,
      ["Content-Type" => "application/json"],
      (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    );
  }

  private function xmlResponse(string $xml, int $status = 200): Response
  {
    return new Response($status, ["Content-Type" => "application/xml; charset=utf-8"], $xml);
  }

  public function testBlueskyProfileFeedYCreateSession(): void
  {
    [$http, $transport] = $this->buildStack();
    $provider = new BlueskyProvider($transport);

    $http->push($this->jsonResponse([
      "did" => "did:plc:eber110",
      "handle" => "eber.bsky.social",
      "displayName" => "Eber Dev",
      "description" => "Construyendo PHP PSR",
      "avatar" => "https://cdn.bsky.app/avatar.jpg",
      "followersCount" => 320,
      "followsCount" => 85,
      "postsCount" => 44,
    ]));

    $profile = $provider->getProfile("https://bsky.app/profile/eber.bsky.social");
    self::assertSame("bluesky", $profile->network);
    self::assertSame("did:plc:eber110", $profile->id);
    self::assertSame("eber.bsky.social", $profile->username);
    self::assertSame(320, $profile->followersCount);
    self::assertSame("https://bsky.app/profile/eber.bsky.social", $profile->profileUrl);

    $http->push($this->jsonResponse([
      "feed" => [
        [
          "post" => [
            "uri" => "at://did:plc:eber110/app.bsky.feed.post/3kabc123",
            "cid" => "bafyreia1",
            "author" => ["handle" => "eber.bsky.social", "displayName" => "Eber Dev"],
            "record" => [
              "text" => "Lanzando SocialKit v0.1.0!",
              "createdAt" => "2026-12-27T14:00:00Z",
            ],
            "likeCount" => 18,
            "replyCount" => 3,
            "repostCount" => 5,
            "quoteCount" => 2,
            "embed" => [
              '$type' => "app.bsky.embed.images#view",
              "images" => [
                [
                  "fullsize" => "https://cdn.bsky.app/img1.jpg",
                  "thumb" => "https://cdn.bsky.app/img1_thumb.jpg",
                  "alt" => "Captura de código",
                  "aspectRatio" => ["width" => 1200, "height" => 630],
                ],
              ],
            ],
          ],
        ],
        [
          "post" => [
            "uri" => "at://did:plc:eber110/app.bsky.feed.post/3kdef456",
            "cid" => "bafyreia2",
            "author" => ["handle" => "eber.bsky.social"],
            "record" => [
              "text" => "Video demo",
              "createdAt" => "2026-12-27T12:00:00Z",
            ],
            "embed" => [
              '$type' => "app.bsky.embed.video#view",
              "playlist" => "https://video.bsky.app/playlist.m3u8",
              "thumbnail" => "https://video.bsky.app/thumb.jpg",
              "alt" => "Demo corta",
            ],
          ],
        ],
      ],
    ]));

    $posts = $provider->getFeed("@eber.bsky.social", 5);
    self::assertCount(2, $posts);
    self::assertSame("https://bsky.app/profile/eber.bsky.social/post/3kabc123", $posts[0]->permalink);
    self::assertSame(18, $posts[0]->likesCount);
    self::assertSame(7, $posts[0]->sharesCount);
    self::assertCount(1, $posts[0]->media);
    self::assertSame("image", $posts[0]->media[0]->type);
    self::assertSame("video", $posts[1]->media[0]->type);

    // Sesión con App Password
    $http->push($this->jsonResponse([
      "accessJwt" => "jwt_access_123",
      "refreshJwt" => "jwt_refresh_456",
      "did" => "did:plc:eber110",
      "handle" => "eber.bsky.social",
    ]));

    $token = $provider->createSession("@eber.bsky.social", "xxxx-xxxx-xxxx-xxxx");
    self::assertSame("bluesky", $token->network);
    self::assertSame("jwt_access_123", $token->accessToken);
    self::assertSame("did:plc:eber110", $token->externalAccountId);

    // Bloqueo SSRF en PDS privado
    $this->expectException(SocialSecurityException::class);
    $provider->createSession("eber.bsky.social", "pass", "https://127.0.0.1");
  }

  public function testMastodonFederadoYBloqueoSsrf(): void
  {
    [$http, $transport] = $this->buildStack();
    $provider = new MastodonProvider($transport);

    $accountFixture = [
      "id" => "109876",
      "username" => "eber",
      "acct" => "eber",
      "display_name" => "Eber FOSS",
      "note" => "<p>Hola <strong>mundo</strong><br />PHP &amp; Open Source</p>",
      "avatar" => "https://fosstodon.org/avatars/eber.png",
      "url" => "https://fosstodon.org/@eber",
      "followers_count" => 410,
      "following_count" => 120,
      "statuses_count" => 88,
    ];

    $http->push($this->jsonResponse($accountFixture));
    $profile = $provider->getProfile("eber@fosstodon.org");

    self::assertSame("mastodon", $profile->network);
    self::assertSame("eber@fosstodon.org", $profile->username);
    self::assertSame("Hola mundo\nPHP & Open Source", $profile->bio);
    self::assertSame(410, $profile->followersCount);

    // Feed: 1 lookup + 1 statuses
    $http->push($this->jsonResponse($accountFixture));
    $http->push($this->jsonResponse([
      [
        "id" => "st-1",
        "created_at" => "2026-12-27T13:30:00.000Z",
        "url" => "https://fosstodon.org/@eber/st-1",
        "content" => "<p>Nuevo paquete Composer PSR!</p>",
        "favourites_count" => 12,
        "replies_count" => 2,
        "reblogs_count" => 4,
        "account" => $accountFixture,
        "media_attachments" => [
          [
            "type" => "image",
            "url" => "https://fosstodon.org/media/1.png",
            "preview_url" => "https://fosstodon.org/media/1_small.png",
            "description" => "Banner",
            "meta" => ["original" => ["width" => 800, "height" => 600]],
          ],
        ],
      ],
    ]));

    $posts = $provider->getFeed("https://fosstodon.org/@eber", 5);
    self::assertCount(1, $posts);
    self::assertSame("Nuevo paquete Composer PSR!", $posts[0]->text);
    self::assertSame(12, $posts[0]->likesCount);
    self::assertSame(800, $posts[0]->media[0]->width);

    // Bloqueo SSRF contra instancia local/interna
    $this->expectException(SocialSecurityException::class);
    $provider->getProfile("admin@169.254.169.254");
  }

  public function testYouTubeRssGratisYModoApiKey(): void
  {
    [$http, $transport] = $this->buildStack();
    $youtubeFree = new YouTubeProvider($transport);

    $atomFeed = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<feed xmlns:yt="http://www.youtube.com/xml/schemas/2015"
      xmlns:media="http://search.yahoo.com/mrss/"
      xmlns="http://www.w3.org/2005/Atom">
  <title>Canal Eber Dev</title>
  <author>
    <name>Canal Eber Dev</name>
    <uri>https://www.youtube.com/channel/UC1234567890abcdef</uri>
  </author>
  <entry>
    <id>yt:video:abc123XYZ</id>
    <yt:videoId>abc123XYZ</yt:videoId>
    <title>Tutorial PHP PSR-18</title>
    <link rel="alternate" href="https://www.youtube.com/watch?v=abc123XYZ"/>
    <author><name>Canal Eber Dev</name></author>
    <published>2026-12-27T11:00:00+00:00</published>
    <media:group>
      <media:description>Aprende a usar clientes HTTP estándar en PHP.</media:description>
      <media:thumbnail url="https://i.ytimg.com/vi/abc123XYZ/hqdefault.jpg" width="480" height="360"/>
      <media:community>
        <media:starRating count="250" average="5.00"/>
        <media:statistics views="4200"/>
      </media:community>
    </media:group>
  </entry>
</feed>
XML;

    $http->push($this->xmlResponse($atomFeed));
    $videos = $youtubeFree->getFeed("UC1234567890abcdef", 5);
    self::assertCount(1, $videos);
    self::assertSame("abc123XYZ", $videos[0]->id);
    self::assertSame("https://www.youtube.com/watch?v=abc123XYZ", $videos[0]->permalink);
    self::assertSame(4200, $videos[0]->viewsCount);
    self::assertSame(250, $videos[0]->likesCount);
    self::assertSame("video", $videos[0]->media[0]->type);
    self::assertSame("https://i.ytimg.com/vi/abc123XYZ/hqdefault.jpg", $videos[0]->media[0]->thumbnailUrl);

    // @handle sin API Key debe informar con SocialAuthException
    try {
      $youtubeFree->getProfile("@EberDev");
      self::fail("Se esperaba SocialAuthException al consultar @handle sin API Key.");
    } catch (SocialAuthException) {
      $this->addToAssertionCount(1);
    }

    // Con API Key: perfil completo con suscriptores + playlistItems para > 15 videos
    $youtubeApi = new YouTubeProvider($transport, apiKey: "AIzaSyFakeKey");
    $http->push($this->jsonResponse([
      "items" => [
        [
          "id" => "UC1234567890abcdef",
          "snippet" => [
            "title" => "Canal Eber Dev",
            "description" => "Videos de PHP y arquitectura.",
            "customUrl" => "@eberdev",
            "thumbnails" => ["high" => ["url" => "https://yt3.ggpht.com/avatar.jpg"]],
          ],
          "statistics" => [
            "subscriberCount" => "15400",
            "videoCount" => "92",
            "hiddenSubscriberCount" => false,
          ],
        ],
      ],
    ]));

    $profile = $youtubeApi->getProfile("@eberdev");
    self::assertSame(15400, $profile->followersCount);
    self::assertSame(92, $profile->postsCount);
    self::assertSame("eberdev", $profile->username);
  }

  public function testRss2YAtom1YBloqueoXxe(): void
  {
    [$http, $transport] = $this->buildStack();
    $rssProvider = new RssFeedProvider($transport);

    $rssXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:media="http://search.yahoo.com/mrss/" xmlns:dc="http://purl.org/dc/elements/1.1/">
  <channel>
    <title>Blog Técnico de Eber</title>
    <link>https://blog.eber.dev</link>
    <description>Artículos sobre arquitectura PHP.</description>
    <image><url>https://blog.eber.dev/logo.png</url></image>
    <item>
      <title>Por qué adoptar PSR</title>
      <link>https://blog.eber.dev/adoptar-psr</link>
      <guid>post-1</guid>
      <dc:creator>Eber</dc:creator>
      <pubDate>Sun, 27 Dec 2026 10:00:00 +0000</pubDate>
      <description><![CDATA[<p>Interoperabilidad real en <b>PHP 8+</b>.</p>]]></description>
      <enclosure url="https://blog.eber.dev/cover.jpg" type="image/jpeg" length="12345" />
    </item>
  </channel>
</rss>
XML;

    $http->push($this->xmlResponse($rssXml));
    $profile = $rssProvider->getProfile("https://blog.eber.dev/feed.xml");
    self::assertSame("Blog Técnico de Eber", $profile->displayName);
    self::assertSame("https://blog.eber.dev/logo.png", $profile->avatarUrl);
    self::assertSame(1, $profile->postsCount);

    $http->push($this->xmlResponse($rssXml));
    $posts = $rssProvider->getFeed("https://blog.eber.dev/feed.xml", 5);
    self::assertCount(1, $posts);
    self::assertStringContainsString("Por qué adoptar PSR", $posts[0]->text);
    self::assertStringContainsString("Interoperabilidad real en PHP 8+.", $posts[0]->text);
    self::assertSame("https://blog.eber.dev/cover.jpg", $posts[0]->media[0]->url);

    // Atom 1.0 (Substack/Dev.to)
    $atomXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<feed xmlns="http://www.w3.org/2005/Atom">
  <title>Newsletter Substack</title>
  <id>https://eber.substack.com/feed</id>
  <link rel="alternate" href="https://eber.substack.com"/>
  <entry>
    <id>tag:substack,2026:1</id>
    <title>Edición #12</title>
    <link rel="alternate" href="https://eber.substack.com/p/edicion-12"/>
    <link rel="enclosure" href="https://cdn.substack.com/img12.png" type="image/png"/>
    <updated>2026-12-27T09:00:00Z</updated>
    <author><name>Eber</name></author>
    <summary>Resumen semanal de herramientas PHP.</summary>
  </entry>
</feed>
XML;

    $http->push($this->xmlResponse($atomXml));
    $atomPosts = $rssProvider->getFeed("https://eber.substack.com/feed", 5);
    self::assertCount(1, $atomPosts);
    self::assertSame("https://eber.substack.com/p/edicion-12", $atomPosts[0]->permalink);
    self::assertSame("https://cdn.substack.com/img12.png", $atomPosts[0]->media[0]->url);

    // Ataque XXE debe ser bloqueado por SafeXmlParser
    $xxePayload = '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><rss><channel><item><title>&xxe;</title></item></channel></rss>';
    $http->push($this->xmlResponse($xxePayload));

    try {
      $rssProvider->getFeed("https://attacker.example.com/xxe.xml");
      self::fail("Se esperaba SocialSecurityException ante DOCTYPE/XXE.");
    } catch (SocialSecurityException) {
      $this->addToAssertionCount(1);
    }

    // Límite de tamaño máximo
    $this->expectException(SocialSecurityException::class);
    SafeXmlParser::parse(str_repeat("a", 500), "rss", maxBytes: 100);
  }

  public function testOEmbedListaBlancaTodasLasPlataformas(): void
  {
    [$http, $transport] = $this->buildStack();
    $oembed = new OEmbedProvider($transport, metaAccessToken: "app_id|client_token", maxWidth: 540, omitScript: true);

    self::assertTrue($oembed->supportsUrl("https://youtu.be/dQw4w9WgXcQ"));
    self::assertTrue($oembed->supportsUrl("https://www.tiktok.com/@user/video/123"));
    self::assertTrue($oembed->supportsUrl("https://x.com/eber/status/999"));
    self::assertTrue($oembed->supportsUrl("https://bsky.app/profile/eber.bsky.social/post/3kabc"));
    self::assertTrue($oembed->supportsUrl("https://vimeo.com/123456789"));
    self::assertTrue($oembed->supportsUrl("https://www.instagram.com/p/Cabc123/"));
    self::assertFalse($oembed->supportsUrl("https://sitio-desconocido.example.com/video/1"));

    // YouTube oEmbed
    $http->push($this->jsonResponse([
      "html" => '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>',
      "title" => "Demo Video",
      "author_name" => "Eber",
      "thumbnail_url" => "https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg",
      "width" => 540,
      "height" => 304,
      "provider_name" => "YouTube",
    ]));

    $ytEmbed = $oembed->resolve("https://youtu.be/dQw4w9WgXcQ");
    self::assertSame("youtube", $ytEmbed->network);
    self::assertSame("Demo Video", $ytEmbed->title);
    self::assertSame(540, $ytEmbed->width);

    // Instagram oEmbed con metaAccessToken
    $http->push($this->jsonResponse([
      "html" => '<blockquote class="instagram-media"></blockquote>',
      "author_name" => "eber_shop",
      "provider_name" => "Instagram",
    ]));

    $igEmbed = $oembed->resolve("https://www.instagram.com/p/Cabc123/");
    self::assertSame("instagram", $igEmbed->network);
    self::assertStringContainsString("instagram-media", $igEmbed->html);

    // Instagram sin metaAccessToken debe lanzar SocialAuthException
    $oembedSinMeta = new OEmbedProvider($transport);
    try {
      $oembedSinMeta->resolve("https://www.instagram.com/p/Cabc123/");
      self::fail("Se esperaba SocialAuthException para Instagram oEmbed sin token.");
    } catch (SocialAuthException) {
      $this->addToAssertionCount(1);
    }

    // Dominio no soportado
    $this->expectException(SocialCapabilityException::class);
    $oembed->resolve("https://sitio-desconocido.example.com/post/1");
  }

  public function testGitHubYTwinchProviders(): void
  {
    [$http, $transport] = $this->buildStack();

    // GitHub
    $github = new GitHubProvider($transport, defaultToken: "ghp_test_token");
    $http->push($this->jsonResponse([
      "id" => 777,
      "login" => "eber110",
      "name" => "Eber",
      "bio" => "PHP Developer",
      "avatar_url" => "https://avatars.githubusercontent.com/u/777",
      "html_url" => "https://github.com/eber110",
      "followers" => 55,
      "following" => 12,
      "public_repos" => 18,
    ]));

    $ghProfile = $github->getProfile("https://github.com/eber110");
    self::assertSame("eber110", $ghProfile->username);
    self::assertSame(55, $ghProfile->followersCount);
    self::assertSame("Bearer ghp_test_token", $http->requests()[0]->getHeaderLine("Authorization"));

    $http->push($this->jsonResponse([
      [
        "id" => 9001,
        "name" => "social-kit",
        "description" => "Paquete Composer PSR de redes sociales",
        "html_url" => "https://github.com/eber110/social-kit",
        "pushed_at" => "2026-12-27T14:30:00Z",
        "stargazers_count" => 42,
        "forks_count" => 6,
        "open_issues_count" => 1,
        "owner" => ["login" => "eber110"],
      ],
    ]));

    $repos = $github->getFeed("eber110", 3);
    self::assertCount(1, $repos);
    self::assertSame("social-kit: Paquete Composer PSR de redes sociales", $repos[0]->text);
    self::assertSame(42, $repos[0]->likesCount);

    // Twitch
    $twitch = new TwitchProvider(
      transport: $transport,
      clientId: "tw_client_123",
      appAccessToken: "tw_app_token_456",
      clientSecret: "tw_secret_789",
    );

    $http->push($this->jsonResponse([
      "access_token" => "fresh_app_token",
      "expires_in" => 3600,
      "token_type" => "bearer",
    ]));
    $appToken = $twitch->requestAppAccessToken();
    self::assertSame("fresh_app_token", $appToken->accessToken);

    $http->push($this->jsonResponse([
      "data" => [[
        "id" => "424242",
        "login" => "eberlive",
        "display_name" => "EberLive",
        "description" => "Coding streams",
        "profile_image_url" => "https://static-cdn.jtvnw.net/avatar.png",
        "broadcaster_type" => "partner",
      ]],
    ]));
    $http->push($this->jsonResponse(["total" => 1250]));

    $twProfile = $twitch->getProfile("eberlive");
    self::assertTrue($twProfile->verified);
    self::assertSame(1250, $twProfile->followersCount);

    $http->push($this->jsonResponse([
      "data" => [[
        "id" => "vod-1",
        "user_login" => "eberlive",
        "user_name" => "EberLive",
        "title" => "Creando SocialKit en vivo",
        "description" => "Sesión de PHP 8",
        "url" => "https://www.twitch.tv/videos/123456",
        "thumbnail_url" => "https://static-cdn.jtvnw.net/thumb-%{width}x%{height}.jpg",
        "published_at" => "2026-12-27T13:00:00Z",
        "view_count" => 840,
        "duration" => "1h2m30s",
      ]],
    ]));

    $vods = $twitch->getFeed("424242", 5);
    self::assertCount(1, $vods);
    self::assertSame(840, $vods[0]->viewsCount);
    self::assertSame(3750, $vods[0]->media[0]->durationSeconds);
    self::assertSame("https://static-cdn.jtvnw.net/thumb-640x360.jpg", $vods[0]->media[0]->thumbnailUrl);
  }

  public function testIntegracionCompletaSocialClientAggregateFeedYOEmbed(): void
  {
    [$http, $transport, $client] = $this->buildStack();

    $client
      ->registerProvider(new BlueskyProvider($transport))
      ->registerProvider(new GitHubProvider($transport))
      ->registerOEmbedResolver(new OEmbedProvider($transport));

    // 1. Respuesta para GitHub (primera fuente en aggregateFeed)
    $http->push($this->jsonResponse([
      [
        "id" => 100,
        "name" => "frame",
        "description" => "Framework PHP",
        "html_url" => "https://github.com/eber110/frame",
        "pushed_at" => "2026-12-27T13:15:00Z",
        "owner" => ["login" => "eber110"],
      ],
    ]));

    // 2. Respuesta para Bluesky (segunda fuente en aggregateFeed, más reciente)
    $http->push($this->jsonResponse([
      "feed" => [[
        "post" => [
          "uri" => "at://did:plc:1/app.bsky.feed.post/p1",
          "cid" => "bsky-1",
          "author" => ["handle" => "eber.bsky.social"],
          "record" => ["text" => "Post más reciente", "createdAt" => "2026-12-27T14:45:00Z"],
        ],
      ]],
    ]));

    $wall = $client->aggregateFeed([
      ["network" => "github", "handle" => "eber110", "limit" => 5],
      ["network" => "bluesky", "handle" => "eber.bsky.social", "limit" => 5],
    ], limit: 10);

    self::assertCount(2, $wall);
    self::assertSame(["bluesky", "github"], array_map(static fn (SocialPost $p): string => $p->network, $wall));

    $http->push($this->jsonResponse([
      "html" => "<blockquote>Tweet embebido</blockquote>",
      "author_name" => "Eber",
      "provider_name" => "X",
    ]));

    $embed = $client->oembed("https://x.com/eber/status/123456");
    self::assertSame("x", $embed->network);
    self::assertSame("<blockquote>Tweet embebido</blockquote>", $embed->html);
  }
}
