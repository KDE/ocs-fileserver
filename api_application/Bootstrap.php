<?php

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

class Bootstrap extends Flooer_Application_Bootstrap
{
    public function initAppConfig()
    {
        $this->getApplication()->setResource(
            'appConfig',
            (object) parse_ini_file('configs/application.ini', true)
        );
    }

    public function initDispatch()
    {
        parent::initDispatch();
        require_once 'controllers/BaseController.php';
        $dispatch = $this->getApplication()->getResource('dispatch');
        $dispatch->setErrorController('ErrorController'); // Workaround for PHP7
        $dispatch->setLimitMethod(false);
        $dispatch->setRenderErrorPage(false);
        $dispatch->setViewFileSuffix('.xml');
    }

    public function initRequest()
    {
        parent::initRequest();
        $request = $this->getApplication()->getResource('request');
        $request->mapUri();
    }

    public function initResponse()
    {
        parent::initResponse();
        $response = $this->getApplication()->getResource('response');
        $appConfig = $this->getApplication()->getResource('appConfig');
        $response->setHeader(
            'Access-Control-Allow-Origin',
            $appConfig->security['accessControlAllowOrigin']
        );
        $response->setHeader(
            'Access-Control-Allow-Credentials',
            $appConfig->security['accessControlAllowCredentials']
        );
        $response->setHeader(
            'Access-Control-Allow-Methods',
            $appConfig->security['accessControlAllowMethods']
        );
        $response->setHeader(
            'Access-Control-Allow-Headers',
            $appConfig->security['accessControlAllowHeaders']
        );
        $response->setHeader(
            'Access-Control-Max-Age',
            time() + 60 * 60 * 24 * $appConfig->security['accessControlMaxAge']
        );
    }

    public function initCookie()
    {
        // Do not init
    }

    public function initSession()
    {
        // Do not init
    }

    public function initGettext()
    {
        // Do not init
    }

    public function initLog()
    {
        parent::initLog();
        $log = $this->getApplication()->getResource('log');
        $appConfig = $this->getApplication()->getResource('appConfig');
        $log->setFile($appConfig->log['file']);
        $log->setMail($appConfig->log['mail']);
    }

    /**
     * Answers 413 when PHP has thrown the request body away.
     *
     * A POST body larger than post_max_size leaves $_POST and $_FILES empty; all that is left of the
     * upload is a warning in the PHP error log. For this API that is misleading twice over: the
     * method override travels in the form data, so Flooer_Application_Dispatch hands a replacing
     * upload (method=put) to postUpload(), and client_id is gone as well, so isValidSignedUrl()
     * fails - and a file that is merely too large is reported to the member as "Forbidden". Caught
     * here, every POST endpoint answers honestly and names the limit that was hit.
     *
     * Needs the request, the response and the log, and Flooer_Application_Bootstrap calls the init
     * methods in declaration order, so this method has to stay below initRequest(), initResponse()
     * and initLog(). It deliberately runs before initDb(): answering this needs no database.
     */
    public function initRequestBodyLimit()
    {
        $request = $this->getApplication()->getResource('request');
        if ($request->getMethod() !== 'POST' || ! empty($_POST)) {
            return;
        }

        $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        $limit = self::toBytes((string)ini_get('post_max_size'));
        if ($contentLength <= 0 || $limit <= 0 || $contentLength <= $limit) {
            return;
        }

        $message = 'Request body of ' . $contentLength . ' bytes exceeds the limit of ' . $limit
            . ' bytes (post_max_size = ' . ini_get('post_max_size')
            . ', upload_max_filesize = ' . ini_get('upload_max_filesize') . ')';
        $this->getApplication()->getResource('log')->log(
            __METHOD__ . ' - ' . $message . ' :: ' . (string)$request->getUri(),
            LOG_NOTICE
        );

        $response = $this->getApplication()->getResource('response');
        $response->setStatus(413);
        $response->setHeader('Content-Type', 'application/json');
        $response->setBody((string)json_encode(['status' => 'error', 'message' => $message]));
        $response->send();
        exit;
    }

    /**
     * Turns a php.ini shorthand size such as "8M" into bytes. 0 means no limit.
     */
    private static function toBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }

        $number = (int)$value;
        switch (strtolower($value[strlen($value) - 1])) {
            case 'g':
                return $number * 1024 * 1024 * 1024;
            case 'm':
                return $number * 1024 * 1024;
            case 'k':
                return $number * 1024;
            default:
                return $number;
        }
    }

    public function initDb()
    {
        try {
            $db = new Flooer_Db(parse_ini_file('configs/database.ini', true));
            $this->getApplication()->setResource('db', $db);
        } catch (Exception $exception) {
            $response = $this->getApplication()->getResource('response');
            $log = $this->getApplication()->getResource('log');
            $log->log($exception->getMessage(), LOG_ALERT);
            $response->setStatus(500);
            $response->setHeader('Content-Type', 'text/plain');
            $response->setBody('Internal server error');
            $response->send();
            exit;
        }
    }

    public function initModels()
    {
        require_once 'models/BaseModel.php';
        require_once 'models/ModelContainer.php';
        /** @var Flooer_Db $db */
        $db = $this->getApplication()->getResource('db');
        $models = new ModelContainer($db, parse_ini_file('configs/models.ini', true));
        $this->getApplication()->setResource('models', $models);

        require_once 'models/OcsModel.php';
//        $db2 = $this->getApplication()->getResource('db_ocs');
        $dbConfig = parse_ini_file('configs/database.ini', true);
        $modelOcs = new OcsModel($db, $dbConfig);
        $this->getApplication()->setResource('modelOcs', $modelOcs);
    }

    public function initRedisCache()
    {
        $appConfig = $this->getApplication()->getResource('appConfig');
        $config = $appConfig->redis;
        $redisCache = null;
        if (boolval($config['enabled'])) {
            $redisCache = new RedisCache($config);
        }
        $this->getApplication()->setResource('redisCache', $redisCache);
    }
}
