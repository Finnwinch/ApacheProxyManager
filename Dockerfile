FROM php:8.4-apache

RUN apt-get update && apt-get install -y openssh-client

RUN a2enmod rewrite

COPY wwwroot/ /var/www/html/

RUN chown -R www-data:www-data /var/www/html