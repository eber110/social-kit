# SocialKit (`eber110/social-kit`)

[![CI](https://github.com/eber110/social-kit/actions/workflows/ci.yml/badge.svg)](https://github.com/eber110/social-kit/actions/workflows/ci.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/eber110/social-kit.svg?style=flat-square)](https://packagist.org/packages/eber110/social-kit)
[![PHP Version](https://img.shields.io/packagist/php-v/eber110/social-kit.svg?style=flat-square)](https://packagist.org/packages/eber110/social-kit)
[![License](https://img.shields.io/github/license/eber110/social-kit.svg?style=flat-square)](LICENSE)

Librería PHP 8.1+ **agnóstica de framework** y 100% compatible con estándares **PSR (PHP-FIG)** para integrar redes sociales vía API con una interfaz directa, segura y predecible.

Diseñada para cubrir dos enfoques desde un mismo núcleo:
1. **Enfoque público (tiendas, marketplaces y portfolios):** mostrar perfiles, seguidores, feeds normalizados, oEmbed oficiales y muros combinados con caché *stale-on-error* y sin depender de App Reviews en redes abiertas.
2. **Enfoque personal y de equipo (publicación y automatización):** conectar cuentas propias mediante OAuth 2.0 + PKCE o tokens cifrados para validar, programar y publicar contenido desde aplicaciones PHP, CLI o agentes de IA.

## Estándares PSR soportados

`eber110/social-kit` no impone ningún cliente HTTP, caché ni framework concreto. Inyecta las implementaciones de tu proyecto (Eber Framework, Symfony, Laravel, Slim o PHP puro):

| Estándar | Interfaz | Uso en SocialKit |
|---|---|---|
| **PSR-4** | Autoloading | Namespace `Eber110\SocialKit\` |
| **PSR-18** | `Psr\Http\Client\ClientInterface` | Transporte HTTP seguro (protección SSRF y mocks offline) |
| **PSR-17 / PSR-7** | `RequestFactoryInterface`, `StreamFactoryInterface`, `MessageInterface` | Construcción de peticiones y respuestas HTTP |
| **PSR-16** | `Psr\SimpleCache\CacheInterface` | Caché de perfiles, feeds y oEmbed con respaldo *stale-on-error* |
| **PSR-3** | `Psr\Log\LoggerInterface` | Registro estructurado sin exponer tokens ni secretos |
| **PSR-20** | `Psr\Clock\ClockInterface` | Control determinista de expiración de tokens y programación |

## Proveedores disponibles en `v0.1.0` (Bloque 1 — Enfoque Público)

| Proveedor | Clase | Perfil | Feed | Seguidores | Sin App Review |
|---|---|---|---|---|---|
| **Bluesky** | `BlueskyProvider` | Sí | Sí | Sí | Sí (API pública + App Password) |
| **Mastodon** | `MastodonProvider` | Sí | Sí | Sí | Sí (federado con protección SSRF) |
| **YouTube** | `YouTubeProvider` | Sí | Sí (RSS gratis) | Con API Key opcional | Sí |
| **RSS / Atom** | `RssFeedProvider` | Sí | Sí | — | Sí (Medium, Substack, WordPress, Dev.to, Hashnode; anti-XXE) |
| **oEmbed** | `OEmbedProvider` | — | Tarjeta HTML oficial | — | Sí (YouTube, TikTok, X, Bluesky, Vimeo; Instagram con Meta Token) |
| **GitHub** | `GitHubProvider` | Sí | Sí (repos recientes) | Sí | Sí (público o token opcional) |
| **Twitch** | `TwitchProvider` | Sí | Sí (VODs) | Sí | Sí (`Client-Id` + App Access Token) |

## Instalación

```bash
composer require eber110/social-kit
```

## Uso rápido (Enfoque Público — Perfiles, Feeds, oEmbed y Muro Combinado)

```php
<?php

declare(strict_types=1);

use Eber110\SocialKit\Providers\BlueskyProvider;
use Eber110\SocialKit\Providers\GitHubProvider;
use Eber110\SocialKit\Providers\MastodonProvider;
use Eber110\SocialKit\Providers\OEmbedProvider;
use Eber110\SocialKit\Providers\RssFeedProvider;
use Eber110\SocialKit\Providers\TwitchProvider;
use Eber110\SocialKit\Providers\YouTubeProvider;
use Eber110\SocialKit\SocialClient;

$social = new SocialClient(
  httpClient: $psr18Client,
  requestFactory: $psr17RequestFactory,
  streamFactory: $psr17StreamFactory,
  cache: $psr16Cache,   // opcional (habilita caché stale-on-error)
  logger: $psr3Logger,  // opcional
  clock: $psr20Clock,   // opcional
);

$transport = $social->transport();

$social
  ->registerProvider(new BlueskyProvider($transport))
  ->registerProvider(new MastodonProvider($transport))
  ->registerProvider(new YouTubeProvider($transport, apiKey: $_ENV["YOUTUBE_API_KEY"] ?? null))
  ->registerProvider(new RssFeedProvider($transport))
  ->registerProvider(new GitHubProvider($transport, defaultToken: $_ENV["GITHUB_TOKEN"] ?? null))
  ->registerProvider(new TwitchProvider(
    transport: $transport,
    clientId: $_ENV["TWITCH_CLIENT_ID"] ?? "",
    appAccessToken: $_ENV["TWITCH_APP_TOKEN"] ?? null,
  ))
  ->registerOEmbedResolver(new OEmbedProvider($transport));

// 1. Perfil y métricas (con caché PSR-16 y fallback stale-on-error)
$perfil = $social->profile("bluesky", "eber.bsky.social", ttl: 3600);
echo $perfil->displayName . " (" . $perfil->followersCount . " seguidores)";

// 2. Feed individual (YouTube RSS gratis sin API Key usando channel_id)
$videos = $social->feed("youtube", "UC_x5XG1OV2P6uZZ5FSM9Ttw", limit: 6, ttl: 1800);

// 3. Tarjeta oficial oEmbed (YouTube, TikTok, X, Bluesky, Vimeo)
$embed = $social->oembed("https://youtu.be/dQw4w9WgXcQ", ttl: 86400);
echo $embed->html;

// 4. Muro combinado cronológico con aislamiento de fallos por fuente
$muro = $social->aggregateFeed([
  ["network" => "bluesky", "handle" => "eber.bsky.social", "limit" => 4],
  ["network" => "youtube", "target" => "UC_x5XG1OV2P6uZZ5FSM9Ttw", "limit" => 4],
  ["network" => "mastodon", "handle" => "eber@fosstodon.org", "limit" => 4],
  ["network" => "rss", "url" => "https://blog.ejemplo.com/feed.xml", "limit" => 4],
  ["network" => "github", "handle" => "eber110", "limit" => 4],
], limit: 12);
```

## Seguridad integrada por defecto

- **Protección anti-SSRF (`DefaultUrlGuard`):** todas las URLs externas y dominios federados (Mastodon, RSS, PDS de Bluesky) son validados contra esquemas no HTTPS, hosts locales (`.local`, `.internal`, `localhost`) e IPs privadas/reservadas (IPv4/IPv6).
- **Protección anti-XXE (`SafeXmlParser`):** todos los feeds RSS/Atom y YouTube Atom rechazan `<!DOCTYPE` / `<!ENTITY`, deshabilitan red en `libxml` (`LIBXML_NONET`) y aplican límite de tamaño de documento.
- **Redacción automática de secretos:** `SocialToken::__debugInfo()` oculta `accessToken` y `refreshToken` como `[REDACTED]`, y `TokenCipherInterface` permite cifrado autenticado en reposo.

## Hoja de ruta

- [x] **Fase 0:** Base del paquete Composer PSR, pruebas PHPUnit y CI en GitHub Actions (PHP 8.1–8.4).
- [x] **Fase 1 (Núcleo PSR):** Contratos, DTOs inmutables, PKCE/state, caché *stale-on-error*, `UrlGuard` anti-SSRF, `CostGuard`, `ContentValidator` y fachada `SocialClient`.
- [x] **Bloque 1 (`v0.1.0` — Enfoque Público sin App Review):** YouTube (RSS + API Key), Bluesky, Mastodon, RSS/Atom universal, oEmbed oficial, GitHub, Twitch y `aggregateFeed()`.
- [ ] **Bloque 2A (`v0.2.0` — OAuth, Publicador y Planificador):** Instagram (Instagram Login), Threads, Facebook Pages, YouTube uploads, Bluesky, Mastodon, LinkedIn, Telegram, Discord y `PublishPlanner`.
- [ ] **Bloque 2B (`v1.0.0` — Redes Comerciales Extendidas):** Pinterest v5, TikTok (Inbox Draft + Direct Post), X API v2 (Pay-Per-Use con `CostGuard`), Tumblr, Reddit, Dribbble, Vimeo y puente opcional a agregadores.

## Pruebas locales

```bash
composer check
```

## Licencia

Distribuido bajo licencia [MIT](LICENSE).
