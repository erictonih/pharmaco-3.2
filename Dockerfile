FROM php:8.3-cli

WORKDIR /var/www/html

COPY --chown=www-data:www-data . /var/www/html

EXPOSE 8080

CMD ["php", "-S", "0.0.0.0:8080", "-t", "public", "tools/dev-router.php"]
