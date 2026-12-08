FROM php:8.2-apache

# Instalar extensiones PDO para MySQL y habilitar mod_rewrite
RUN docker-php-ext-install pdo pdo_mysql \
    && a2enmod rewrite

# Copiar todos los archivos del proyecto al directorio web de Apache
COPY . /var/www/html/

# Ajustar permisos para el usuario de Apache
RUN chown -R www-data:www-data /var/www/html

EXPOSE 80