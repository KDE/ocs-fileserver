# ocs-fileserver

LICENSE: GNU AGPLv3+

Copyright 2016 by pling GmbH.


## Dependencies

* apache2
* libapache2-mod-php
* mysql-server
* php
* php-mysql
* php-mbstring
* php-xml
* php-curl
* php-gd
* zsync


## Installation

Create configuration files from *.sample.ini to *.ini.

* api_application/configs/application.ini
* api_application/configs/database.ini
* api_application/configs/models.ini
* api_application/configs/clients.ini

Change data directories to rewritable

* data
* data/database
* data/files
* data/logs
* data/thumbnails
* data/zsync


## Tests

The functional tests in tests/Functional drive a running fileserver over HTTP. They create
data for a random test owner and remove it with the GDPR owner delete, so they only run when
OCS_TEST_API_URL names the server. Run them where the server's configs are readable, e.g. in
the local Docker container:

    docker exec -w /srv/ocs-files/current \
        -e OCS_TEST_API_URL=http://localhost:8081/api \
        -e OCS_TEST_CONNECT_TO=localhost:8081:localhost:80 \
        ocs_files_1 vendor/bin/phpunit

The dev dependencies are needed (composer install without --no-dev). Production installs
keep using composer install --no-dev.


## Documents

Please see docs/* for more information.
