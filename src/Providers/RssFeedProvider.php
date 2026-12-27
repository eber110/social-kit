<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Providers;

use Eber110\SocialKit\Dto\ProviderCapabilities;
use Eber110\SocialKit\Dto\SocialMediaItem;
use Eber110\SocialKit\Dto\SocialPost;
use Eber110\SocialKit\Dto\SocialProfile;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Support\SafeXmlParser;
use SimpleXMLElement;

/**
 * Proveedor universal RSS 2.0 y Atom 1.0.
 *
 * Permite consumir blogs y publicaciones abiertas (Medium, Substack, WordPress, Dev.to, Hashnode, etc.)
 * sin API Keys ni App Review, protegido contra SSRF (vía `UrlGuardInterface`) y XXE (vía `SafeXmlParser`).
 */
final class RssFeedProvider extends AbstractProvider
{
  private const MEDIA_NS = "http://search.yahoo.com/mrss/";
  private const CONTENT_NS = "http://purl.org/rss/1.0/modules/content/";
  private const DC_NS = "http://purl.org/dc/elements/1.1/";
  private const ATOM_NS = "http://www.w3.org/2005/Atom";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly int $maxBytes = SafeXmlParser::DEFAULT_MAX_BYTES,
  ) {
  }

  public function name(): string
  {
    return "rss";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: false,
      canReadPublicWithoutAuth: true,
      canOEmbed: false,
      notes: "Compatible con RSS 2.0 y Atom 1.0 (Medium, Substack, WordPress, Dev.to, Hashnode). Protegido contra SSRF y XXE.",
    );
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $xml = $this->fetchXml($target);
    $rootName = strtolower($xml->getName());

    if ($rootName === "feed") {
      return $this->parseAtomProfile($xml, $target);
    }

    if (isset($xml->channel)) {
      return $this->parseRssProfile($xml->channel, $target);
    }

    throw new SocialException("Formato de feed no reconocido (se esperaba RSS 2.0 o Atom 1.0).", $this->name());
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $xml = $this->fetchXml($target);
    $safeLimit = max(1, $limit);
    $rootName = strtolower($xml->getName());

    if ($rootName === "feed") {
      return $this->parseAtomEntries($xml, $target, $safeLimit);
    }

    if (isset($xml->channel)) {
      return $this->parseRssItems($xml->channel, $target, $safeLimit);
    }

    throw new SocialException("Formato de feed no reconocido (se esperaba RSS 2.0 o Atom 1.0).", $this->name());
  }

  private function fetchXml(string $url): SimpleXMLElement
  {
    $raw = $this->transport->getRaw(
      $url,
      ["Accept" => "application/rss+xml, application/atom+xml, application/xml, text/xml;q=0.9"],
      [],
      $this->name(),
    );

    return SafeXmlParser::parse($raw, $this->name(), $this->maxBytes);
  }

  private function parseRssProfile(SimpleXMLElement $channel, string $feedUrl): SocialProfile
  {
    $title = trim((string) $channel->title);
    $link = trim((string) $channel->link);
    $description = SafeXmlParser::htmlToPlainText((string) $channel->description);
    $avatar = isset($channel->image->url) ? trim((string) $channel->image->url) : null;
    $host = (string) (parse_url($link !== "" ? $link : $feedUrl, PHP_URL_HOST) ?? $feedUrl);
    $itemCount = isset($channel->item) ? count($channel->item) : 0;

    return new SocialProfile(
      network: $this->name(),
      id: $feedUrl,
      username: $host,
      displayName: $title !== "" ? $title : $host,
      bio: $description !== "" ? $description : null,
      avatarUrl: $avatar !== null && $avatar !== "" ? $avatar : null,
      profileUrl: $link !== "" ? $link : $feedUrl,
      verified: false,
      followersCount: null,
      followingCount: null,
      postsCount: $itemCount,
      raw: ["feedUrl" => $feedUrl, "format" => "rss"],
    );
  }

  private function parseAtomProfile(SimpleXMLElement $feed, string $feedUrl): SocialProfile
  {
    $title = trim((string) $feed->title);
    $subtitle = SafeXmlParser::htmlToPlainText((string) $feed->subtitle);
    $link = $this->extractAtomLink($feed) ?? $feedUrl;
    $avatar = trim((string) ($feed->logo ?: $feed->icon));
    $host = (string) (parse_url($link, PHP_URL_HOST) ?? $feedUrl);
    $entryCount = isset($feed->entry) ? count($feed->entry) : 0;

    return new SocialProfile(
      network: $this->name(),
      id: trim((string) ($feed->id ?: $feedUrl)),
      username: $host,
      displayName: $title !== "" ? $title : $host,
      bio: $subtitle !== "" ? $subtitle : null,
      avatarUrl: $avatar !== "" ? $avatar : null,
      profileUrl: $link,
      verified: false,
      followersCount: null,
      followingCount: null,
      postsCount: $entryCount,
      raw: ["feedUrl" => $feedUrl, "format" => "atom"],
    );
  }

  /**
   * @return list<SocialPost>
   */
  private function parseRssItems(SimpleXMLElement $channel, string $feedUrl, int $limit): array
  {
    $channelTitle = trim((string) $channel->title);
    $channelHost = (string) (parse_url((string) ($channel->link ?: $feedUrl), PHP_URL_HOST) ?? "rss");
    $posts = [];

    foreach ($channel->item as $item) {
      $title = trim((string) $item->title);
      $link = trim((string) $item->link);
      $guid = trim((string) $item->guid);
      $dc = $item->children(self::DC_NS);
      $contentNs = $item->children(self::CONTENT_NS);

      $rawBody = (string) ($item->description ?: ($contentNs->encoded ?? ""));
      $plainBody = SafeXmlParser::htmlToPlainText($rawBody);
      $text = $this->composeText($title, $plainBody);

      $author = trim((string) ($dc->creator ?: $item->author ?: $channelTitle));
      $publishedAt = SafeXmlParser::parseDate((string) ($item->pubDate ?: ($dc->date ?? "")));
      $media = $this->extractMediaFromElement($item);

      $posts[] = new SocialPost(
        network: $this->name(),
        id: $guid !== "" ? $guid : ($link !== "" ? $link : md5($title . $feedUrl)),
        authorHandle: $channelHost,
        text: $text,
        media: $media,
        permalink: $link !== "" ? $link : null,
        publishedAt: $publishedAt,
        authorName: $author !== "" ? $author : $channelTitle,
        raw: [
          "title" => $title,
          "feedUrl" => $feedUrl,
          "format" => "rss",
        ],
      );

      if (count($posts) >= $limit) {
        break;
      }
    }

    return $posts;
  }

  /**
   * @return list<SocialPost>
   */
  private function parseAtomEntries(SimpleXMLElement $feed, string $feedUrl, int $limit): array
  {
    $feedTitle = trim((string) $feed->title);
    $feedLink = $this->extractAtomLink($feed) ?? $feedUrl;
    $feedHost = (string) (parse_url($feedLink, PHP_URL_HOST) ?? "atom");
    $posts = [];

    foreach ($feed->entry as $entry) {
      $title = trim((string) $entry->title);
      $link = $this->extractAtomLink($entry);
      $id = trim((string) $entry->id);
      $rawBody = (string) ($entry->summary ?: $entry->content);
      $plainBody = SafeXmlParser::htmlToPlainText($rawBody);
      $text = $this->composeText($title, $plainBody);

      $author = trim((string) ($entry->author->name ?? $feed->author->name ?? $feedTitle));
      $publishedAt = SafeXmlParser::parseDate((string) ($entry->published ?: $entry->updated));
      $media = $this->extractMediaFromElement($entry);

      $posts[] = new SocialPost(
        network: $this->name(),
        id: $id !== "" ? $id : ($link ?? md5($title . $feedUrl)),
        authorHandle: $feedHost,
        text: $text,
        media: $media,
        permalink: $link,
        publishedAt: $publishedAt,
        authorName: $author !== "" ? $author : $feedTitle,
        raw: [
          "title" => $title,
          "feedUrl" => $feedUrl,
          "format" => "atom",
        ],
      );

      if (count($posts) >= $limit) {
        break;
      }
    }

    return $posts;
  }

  private function extractAtomLink(SimpleXMLElement $node): ?string
  {
    $fallback = null;

    foreach ($node->link as $link) {
      $attrs = $link->attributes();
      if ($attrs === null) {
        continue;
      }
      $href = trim((string) ($attrs["href"] ?? ""));
      $rel = strtolower(trim((string) ($attrs["rel"] ?? "alternate")));

      if ($href === "") {
        continue;
      }

      if ($rel === "alternate") {
        return $href;
      }

      if ($fallback === null && $rel !== "enclosure" && $rel !== "self") {
        $fallback = $href;
      }
    }

    // Fallback para feeds Atom con namespace explícito
    $atomChildren = $node->children(self::ATOM_NS);
    foreach ($atomChildren->link as $link) {
      $attrs = $link->attributes();
      if ($attrs === null) {
        continue;
      }
      $href = trim((string) ($attrs["href"] ?? ""));
      if ($href !== "") {
        return $href;
      }
    }

    return $fallback;
  }

  /**
   * @return list<SocialMediaItem>
   */
  private function extractMediaFromElement(SimpleXMLElement $node): array
  {
    $media = [];
    $seenUrls = [];

    $push = static function (SocialMediaItem $item) use (&$media, &$seenUrls): void {
      if ($item->url === "" || isset($seenUrls[$item->url])) {
        return;
      }
      $seenUrls[$item->url] = true;
      $media[] = $item;
    };

    // RSS <enclosure url="..." type="image/jpeg" />
    if (isset($node->enclosure)) {
      foreach ($node->enclosure as $enclosure) {
        $attrs = $enclosure->attributes();
        if ($attrs === null) {
          continue;
        }
        $url = trim((string) ($attrs["url"] ?? ""));
        $mime = strtolower(trim((string) ($attrs["type"] ?? "")));
        if ($url !== "") {
          $type = str_starts_with($mime, "video/") ? "video" : "image";
          $push(new SocialMediaItem(type: $type, url: $url, thumbnailUrl: $type === "image" ? $url : null));
        }
      }
    }

    // Atom <link rel="enclosure" href="..." type="..." />
    if (isset($node->link)) {
      foreach ($node->link as $link) {
        $attrs = $link->attributes();
        if ($attrs === null) {
          continue;
        }
        if (strtolower(trim((string) ($attrs["rel"] ?? ""))) !== "enclosure") {
          continue;
        }
        $url = trim((string) ($attrs["href"] ?? ""));
        $mime = strtolower(trim((string) ($attrs["type"] ?? "")));
        if ($url !== "") {
          $type = str_starts_with($mime, "video/") ? "video" : "image";
          $push(new SocialMediaItem(type: $type, url: $url, thumbnailUrl: $type === "image" ? $url : null));
        }
      }
    }

    // Media RSS (media:content y media:thumbnail)
    $mediaNs = $node->children(self::MEDIA_NS);
    foreach ($mediaNs->content as $content) {
      $attrs = $content->attributes();
      if ($attrs === null) {
        continue;
      }
      $url = trim((string) ($attrs["url"] ?? ""));
      $medium = strtolower(trim((string) ($attrs["medium"] ?? "")));
      $mime = strtolower(trim((string) ($attrs["type"] ?? "")));
      if ($url !== "") {
        $type = ($medium === "video" || str_starts_with($mime, "video/")) ? "video" : "image";
        $push(new SocialMediaItem(
          type: $type,
          url: $url,
          thumbnailUrl: $type === "image" ? $url : null,
          width: isset($attrs["width"]) ? (int) $attrs["width"] : null,
          height: isset($attrs["height"]) ? (int) $attrs["height"] : null,
        ));
      }
    }

    foreach ($mediaNs->thumbnail as $thumb) {
      $attrs = $thumb->attributes();
      if ($attrs === null) {
        continue;
      }
      $url = trim((string) ($attrs["url"] ?? ""));
      if ($url !== "") {
        $push(SocialMediaItem::image(
          url: $url,
          width: isset($attrs["width"]) ? (int) $attrs["width"] : null,
          height: isset($attrs["height"]) ? (int) $attrs["height"] : null,
        ));
      }
    }

    return $media;
  }

  private function composeText(string $title, string $body): string
  {
    if ($title === "") {
      return $body;
    }

    if ($body === "" || str_starts_with($body, $title)) {
      return $body !== "" ? $body : $title;
    }

    return $title . "\n\n" . $body;
  }
}
