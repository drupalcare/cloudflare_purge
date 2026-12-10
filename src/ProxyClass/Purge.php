<?php
// phpcs:ignoreFile
// cspell:ignore hostnames

/**
 * This file was generated via php core/scripts/generate-proxy-class.php 'Drupal\cloudflare_purge\Purge' "modules/contrib/cloudflare_purge/src".
 */

namespace Drupal\cloudflare_purge\ProxyClass {

    /**
     * Provides a proxy class for \Drupal\cloudflare_purge\Purge.
     *
     * @see \Drupal\Component\ProxyBuilder
     */
    class Purge implements \Drupal\cloudflare_purge\PurgeInterface
    {

        use \Drupal\Core\DependencyInjection\DependencySerializationTrait;

        /**
         * The id of the original proxied service.
         *
         * @var string
         */
        protected $drupalProxyOriginalServiceId;

        /**
         * The real proxied service, after it was lazy loaded.
         *
         * @var \Drupal\cloudflare_purge\Purge
         */
        protected $service;

        /**
         * The service container.
         *
         * @var \Symfony\Component\DependencyInjection\ContainerInterface
         */
        protected $container;

        /**
         * Constructs a ProxyClass Drupal proxy object.
         *
         * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
         *   The container.
         * @param string $drupal_proxy_original_service_id
         *   The service ID of the original service.
         */
        public function __construct(\Symfony\Component\DependencyInjection\ContainerInterface $container, $drupal_proxy_original_service_id)
        {
            $this->container = $container;
            $this->drupalProxyOriginalServiceId = $drupal_proxy_original_service_id;
        }

        /**
         * Lazy loads the real service from the container.
         *
         * @return object
         *   Returns the constructed real service.
         */
        protected function lazyLoadItself()
        {
            if (!isset($this->service)) {
                $this->service = $this->container->get($this->drupalProxyOriginalServiceId);
            }

            return $this->service;
        }

        /**
         * {@inheritdoc}
         */
        public function purgeEverything(bool $showMessage = true): \Drupal\cloudflare_purge\CloudflarePurgeResult
        {
            return $this->lazyLoadItself()->purgeEverything($showMessage);
        }

        /**
         * {@inheritdoc}
         */
        public function purgeByUrls(array $urls, bool $showMessage = true): \Drupal\cloudflare_purge\CloudflarePurgeResult
        {
            return $this->lazyLoadItself()->purgeByUrls($urls, $showMessage);
        }

        /**
         * {@inheritdoc}
         */
        public function purgeByTags(array $tags, bool $showMessage = true): \Drupal\cloudflare_purge\CloudflarePurgeResult
        {
            return $this->lazyLoadItself()->purgeByTags($tags, $showMessage);
        }

        /**
         * {@inheritdoc}
         */
        public function purgeByPrefixes(array $prefixes, bool $showMessage = true): \Drupal\cloudflare_purge\CloudflarePurgeResult
        {
            return $this->lazyLoadItself()->purgeByPrefixes($prefixes, $showMessage);
        }

        /**
         * {@inheritdoc}
         */
        public function purgeByHostnames(array $hostnames, bool $showMessage = true): \Drupal\cloudflare_purge\CloudflarePurgeResult
        {
            return $this->lazyLoadItself()->purgeByHostnames($hostnames, $showMessage);
        }

        /**
         * {@inheritdoc}
         */
        public function hasCredentials(): bool
        {
            return $this->lazyLoadItself()->hasCredentials();
        }

        /**
         * {@inheritdoc}
         */
        public function setStringTranslation(\Drupal\Core\StringTranslation\TranslationInterface $translation)
        {
            return $this->lazyLoadItself()->setStringTranslation($translation);
        }

    }

}

