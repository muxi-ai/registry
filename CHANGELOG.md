# Changelog

## 2026-12-30

### Fixed

- Generated READMEs use `gpt-5.4-mini`. OpenAI shuts down `gpt-4o-mini` on January 14, 2027, and after that every formation without a README would get the basic template.

## 2026-12-27

### Security

- Updated the Composer packages `guzzlehttp/psr7`, `symfony/http-client` and `squizlabs/php_codesniffer` for their security advisories.
- Updated `webpack` and `babel` in the build tools, and removed `webpack-dev-server`, which nothing used.
