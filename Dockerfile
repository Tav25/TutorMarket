FROM wordpress:php8.3-apache

COPY --chown=www-data:www-data wp-content/plugins/tutor-core-system/ /usr/src/wordpress/wp-content/plugins/tutor-core-system/
COPY --chown=www-data:www-data wp-content/themes/tutor-market-theme/ /usr/src/wordpress/wp-content/themes/tutor-market-theme/
COPY deploy/amvera/entrypoint.sh /usr/local/bin/marlevox-entrypoint
COPY deploy/amvera/apache2-marlevox.sh /usr/local/bin/apache2-marlevox
COPY deploy/amvera/php.ini /usr/local/etc/php/conf.d/marlevox.ini
COPY deploy/amvera/apache.conf /etc/apache2/conf-available/marlevox.conf
COPY deploy/amvera/config.php /opt/marlevox/config.php

RUN chmod 755 /usr/local/bin/marlevox-entrypoint /usr/local/bin/apache2-marlevox \
    && a2enmod headers && a2enconf marlevox
ENV WORDPRESS_CONFIG_EXTRA="require '/opt/marlevox/config.php';"

ENTRYPOINT ["marlevox-entrypoint"]
CMD ["apache2-marlevox"]
