FROM php:8.4-apache

RUN a2enmod rewrite

COPY wwwroot/ /var/www/html/

RUN chown -R www-data:www-data /var/www/html