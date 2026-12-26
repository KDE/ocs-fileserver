<?php

use Ocs\Storage\FilesystemAdapter;

/**
 * ocs-fileserver
 *
 * Copyright 2016 by pling GmbH.
 *
 * This file is part of ocs-fileserver.
 *
 * ocs-fileserver is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * ocs-fileserver is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with Foobar.  If not, see <http://www.gnu.org/licenses/>.
 **/

class Index extends BaseController
{
    public function getIndex()
    {
        if ($this->_isAllowedAccess()) {
            $this->_setResponseContent('success');
            return;
        }

        $this->response->setStatus(403);
        throw new Flooer_Exception('Forbidden', LOG_NOTICE);
    }

    public function getHealth()
    {
        $filesystem = new FilesystemAdapter($this->appConfig);
        if (! $filesystem->isFile($this->appConfig->general['filesDir'] . '/empty')) {
            $this->response->setStatus(500);
            throw new Flooer_Exception('Internal Server Error: Resource not accessible.', LOG_NOTICE);
        }

        $data = ['message' => "I'm alive."];

        // The limits the worker that answered really runs with. Neither `php-fpm -i` nor the CLI can
        // tell: the first reports the master's ini, the second its own - and when the vhost proxies
        // /api to a socket owned by a pool without the upload overrides, everything looks configured
        // while the defaults apply. Only a request through the pool tells the truth, which is what
        // this is for; `sapi` and `ini_file` say who answered. Behind the credentials, like getIndex().
        if ($this->_isAllowedAccess()) {
            $data['limits'] = [
                'post_max_size'       => ini_get('post_max_size'),
                'upload_max_filesize' => ini_get('upload_max_filesize'),
                'max_input_time'      => ini_get('max_input_time'),
                // public/api/index.php lowers this one at runtime, so it differs from the pool value.
                'max_execution_time'  => ini_get('max_execution_time'),
                'memory_limit'        => ini_get('memory_limit'),
                'sapi'                => php_sapi_name(),
                'ini_file'            => (string)php_ini_loaded_file(),
            ];
        }

        $this->_setResponseContent('success', $data);
    }
}
