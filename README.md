# SocialKit (`eber110/social-kit`)

[![CI](https://github.com/eber110/social-kit/actions/workflows/ci.yml/badge.svg)](https://github.com/eber110/social-kit/actions/workflows/ci.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/eber110/social-kit.svg?style=flat-square)](https://packagist.org/packages/eber110/social-kit)
[![PHP Version](https://img.shields.io/packagist/php-v/eber110/social-kit.svg?style=flat-square)](https://packagist.org/packages/eber110/social-kit)
[![License](https://img.shields.io/github/license/eber110/social-kit.svg?style=flat-square)](LICENSE)

Librería PHP 8.1+ **agnóstica de framework** y 100% compatible con estándares **PSR (PHP-FIG)** para integrar redes sociales vía API con una interfaz limpia, segura y predecible.

Diseñada para cubrir dos escenarios clave desde un mismo núcleo:
1. **Enfoque público (tiendas, marketplaces y portfolios):** mostrar perfiles, seguidores, feeds normalizados, oEmbed y muros combinados con caché *stale-on-error* y sin depender de App Reviews en redes abiertas.
2. **Enfoque personal y de equipo (publicación y automatización):** conectar cuentas propias mediante OAuth 2.0 + PKCE o tokens cifrados para validar, programar y publicar contenido desde aplicaciones PHP, CLI o agentes de IA.

## Estándares PSR soportados

`eber110/social-kit` no impone ningún cliente HTTP, caché ni framework concreto. Inyecta las implementaciones de tu proyecto (Eber Framework, Symfony, Laravel, Slim o PHP puro):

| Estándar | Interfaz | Uso en SocialKit |
|---|---|---|
| **PSR-4** | Autoloading | Namespace `Eber110\SocialKit\` |
| **PSR-18** | `Psr\Http\Client\ClientInterface` | Transporte HTTP seguro (con soporte SSRF guard y mocks offline) |
| **PSR-17 / PSR-7** | `RequestFactoryInterface`, `StreamFactoryInterface`, `MessageInterface` | Construcción de peticiones y respuestas HTTP |
| **PSR-16** | `Psr\SimpleCache\CacheInterface` | Caché de perfiles, feeds y oEmbed con respaldo *stale-on-error* |
| **PSR-3** | `Psr\Log\LoggerInterface` | Registro estructurado sin exponer tokens ni secretos |
| **PSR-20** | `Psr\Clock\ClockInterface` | Control determinista de expiración de tokens y programación |

## Instalación

```bash
composer require eber110/social-kit
```

## Uso rápido

```php
<?php

declare(strict_types=1);

use Eber110\SocialKit\SocialClient;

$social = new SocialClient(
  httpClient: $psr18Client,
  requestFactory: $psr17RequestFactory,
  streamFactory: $psr17StreamFactory,
  cache: $psr16Cache,
  logger: $psr3Logger,
  clock: $psr20Clock,
);

// Registro modular de proveedores
$social->registerProvider($provider);
```

## Hoja de ruta

- [x] **Fase 0:** Base del paquete Composer PSR, pruebas PHPUnit y CI en GitHub Actions.
- [x] **Fase 1 (Núcleo PSR):** Contratos, DTOs inmutables (`SocialProfile`, `SocialPost`, `OEmbedResult`, `PublishPayload`, `PublishResult`), PKCE/state, caché *stale-on-error*, `UrlGuard` anti-SSRF, `CostGuard`, `ContentValidator` y fachada `SocialClient`.
- [ ] **Bloque 1 (`v0.1.0` — Enfoque Público sin App Review):** YouTube (RSS + API Key), Bluesky, Mastodon, RSS/Atom universal (Medium, Substack, WordPress, Dev.to, Hashnode), oEmbed oficial (Instagram, TikTok, YouTube, X, Bluesky, Vimeo), GitHub, Twitch y `aggregateFeed()`.
- [ ] **Bloque 2A (`v0.2.0` — OAuth, Publicador y Planificador):** Instagram (Instagram Login), Threads, Facebook Pages, YouTube uploads, Bluesky, Mastodon, LinkedIn, Telegram, Discord y `PublishPlanner`.
- [ ] **Bloque 2B (`v1.0.0` — Redes Comerciales Extendidas):** Pinterest v5, TikTok (Inbox Draft + Direct Post), X API v2 (Pay-Per-Use con `CostGuard`), Tumblr, Reddit, Dribbble, Vimeo y puente opcional a agregadores.

## Pruebas locales

```bash
composer check
```

## Licencia

Distribuido bajo licencia [MIT](LICENSE).
