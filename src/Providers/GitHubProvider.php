<?php

declare(strict_types=1);

namespace Eber110\SocialKit\Providers;

use Eber110\SocialKit\Dto\ProviderCapabilities;
use Eber110\SocialKit\Dto\SocialPost;
use Eber110\SocialKit\Dto\SocialProfile;
use Eber110\SocialKit\Dto\SocialToken;
use Eber110\SocialKit\Exceptions\SocialException;
use Eber110\SocialKit\Http\PsrHttpTransport;
use Eber110\SocialKit\Support\SafeXmlParser;

/**
 * Proveedor público de GitHub (REST API v3).
 *
 * Ideal para portfolios técnicos y perfiles de desarrolladores: obtiene bio, seguidores y
 * repositorios públicos actualizados sin autenticación (60 req/h) o con token opcional (5.000 req/h).
 */
final class GitHubProvider extends AbstractProvider
{
  private const API_ORIGIN = "https://api.github.com";

  public function __construct(
    private readonly PsrHttpTransport $transport,
    private readonly ?string $defaultToken = null,
  ) {
  }

  public function name(): string
  {
    return "github";
  }

  public function capabilities(): ProviderCapabilities
  {
    return new ProviderCapabilities(
      canReadProfile: true,
      canReadFeed: true,
      canReadFollowers: true,
      canReadPublicWithoutAuth: true,
      canOEmbed: false,
      notes: "Lectura pública sin autenticación (60 req/h) o con token Bearer opcional (5.000 req/h).",
    );
  }

  public function allowedDomains(): array
  {
    return ["api.github.com"];
  }

  public function getProfile(string $target, ?SocialToken $token = null): SocialProfile
  {
    $username = $this->normalizeUsername($target);
    $url = self::API_ORIGIN . "/users/" . rawurlencode($username);
    $data = $this->transport->getJson($url, $this->buildHeaders($token), $this->allowedDomains(), $this->name());

    $login = (string) ($data["login"] ?? $username);
    $displayName = isset($data["name"]) && trim((string) $data["name"]) !== ""
      ? (string) $data["name"]
      : $login;

    return new SocialProfile(
      network: $this->name(),
      id: (string) ($data["id"] ?? $login),
      username: $login,
      displayName: $displayName,
      bio: isset($data["bio"]) && trim((string) $data["bio"]) !== "" ? (string) $data["bio"] : null,
      avatarUrl: isset($data["avatar_url"]) ? (string) $data["avatar_url"] : null,
      profileUrl: isset($data["html_url"]) ? (string) $data["html_url"] : ("https://github.com/" . rawurlencode($login)),
      verified: false,
      followersCount: isset($data["followers"]) ? (int) $data["followers"] : null,
      followingCount: isset($data["following"]) ? (int) $data["following"] : null,
      postsCount: isset($data["public_repos"]) ? (int) $data["public_repos"] : null,
      raw: $data,
    );
  }

  public function getFeed(string $target, int $limit = 10, ?SocialToken $token = null): array
  {
    $username = $this->normalizeUsername($target);
    $safeLimit = max(1, min(100, $limit));

    $url = self::API_ORIGIN . "/users/" . rawurlencode($username) . "/repos?" . http_build_query([
      "sort" => "updated",
      "direction" => "desc",
      "per_page" => $safeLimit,
      "type" => "owner",
    ], "", "&", PHP_QUERY_RFC3986);

    $repos = $this->transport->getJson($url, $this->buildHeaders($token), $this->allowedDomains(), $this->name());
    $posts = [];

    foreach ($repos as $repo) {
      if (!is_array($repo)) {
        continue;
      }

      $owner = isset($repo["owner"]) && is_array($repo["owner"]) ? $repo["owner"] : [];
      $repoName = (string) ($repo["name"] ?? "");
      $description = trim((string) ($repo["description"] ?? ""));
      $text = $description !== "" ? "{$repoName}: {$description}" : $repoName;
      $dateRaw = isset($repo["pushed_at"]) ? (string) $repo["pushed_at"] : (isset($repo["updated_at"]) ? (string) $repo["updated_at"] : null);

      $posts[] = new SocialPost(
        network: $this->name(),
        id: (string) ($repo["id"] ?? $repoName),
        authorHandle: (string) ($owner["login"] ?? $username),
        text: $text,
        media: [],
        permalink: isset($repo["html_url"]) ? (string) $repo["html_url"] : null,
        publishedAt: SafeXmlParser::parseDate($dateRaw),
        authorName: (string) ($owner["login"] ?? $username),
        likesCount: isset($repo["stargazers_count"]) ? (int) $repo["stargazers_count"] : null,
        commentsCount: isset($repo["open_issues_count"]) ? (int) $repo["open_issues_count"] : null,
        sharesCount: isset($repo["forks_count"]) ? (int) $repo["forks_count"] : null,
        viewsCount: isset($repo["watchers_count"]) ? (int) $repo["watchers_count"] : null,
        raw: $repo,
      );

      if (count($posts) >= $safeLimit) {
        break;
      }
    }

    return $posts;
  }

  private function normalizeUsername(string $target): string
  {
    $trimmed = trim($target);
    if (preg_match('#github\.com/([a-zA-Z0-9-]+)#i', $trimmed, $matches) === 1) {
      $trimmed = $matches[1];
    }

    $username = ltrim($trimmed, "@");
    if ($username === "" || preg_match('/^[a-zA-Z0-9-]+$/', $username) !== 1) {
      throw new SocialException("Nombre de usuario de GitHub inválido.", $this->name());
    }

    return $username;
  }

  /**
   * @return array<string, string>
   */
  private function buildHeaders(?SocialToken $token): array
  {
    $headers = [
      "Accept" => "application/vnd.github+json",
      "X-GitHub-Api-Version" => "2022-11-28",
    ];

    $bearer = $token !== null && $token->accessToken !== ""
      ? $token->accessToken
      : $this->defaultToken;

    if ($bearer !== null && trim($bearer) !== "") {
      $headers["Authorization"] = "Bearer " . trim($bearer);
    }

    return $headers;
  }
}
