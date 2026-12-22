<?php

use Aws\Credentials\Credentials;
use Aws\S3\S3Client;
use Ocs\Filter\File\Filename;
use Ocs\Storage\FilesystemAdapter;
use Ocs\Url\UrlSigner;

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
class Files extends BaseController
{
    public const MIN_TIME = 60; // window unit (1 min) for the coarse per-IP safety net

    // --- Download link verification / rate limiting ---
    // Defaults; override via the [download] section in application.ini.
    public const MAX_LINK_AGE = 172800;      // 48h – hard cap on token age (recency proof, kills old shared links)
    public const ACTIVATION_WINDOW = 900;    // 15 min – "click clock": starts on the FIRST click, not at render time
    public const MAX_SERVES_PER_TOKEN = 3;   // serves allowed per token within the window (resume/retry/mirror)
    public const IP_SAFETY_LIMIT = 60;       // coarse per-IP requests/min, NAT-tolerant net against bulk scraping

    /**
     * @throws Flooer_Exception
     */
    public function getIndex()
    {
        $originId = null;
        $status = 'active';
        $clientId = null;
        $ownerId = null;
        $collectionId = null;
        $collectionStatus = 'active';
        $collectionCategory = null;
        $collectionTags = null; // Comma-separated list
        $collectionContentId = null;
        $types = null;  // Comma-separated list
        $category = null;
        $tags = null; // Comma-separated list
        $ocsCompatibility = 'all';
        $contentId = null;
        $search = null; // 3 or more strings
        $ids = null; // Comma-separated list
        $favoriteIds = [];
        $downloadedTimeperiodBegin = null; // Datetime format
        $downloadedTimeperiodEnd = null; // Datetime format
        $sort = 'name';
        $perpage = $this->appConfig->general['perpage'];
        $page = 1;

        if (! empty($this->request->origin_id)) {
            $originId = $this->request->origin_id;
        }
        if (! empty($this->request->status)) {
            $status = $this->request->status;
        }
        if (! empty($this->request->client_id)) {
            $clientId = $this->request->client_id;
        }
        if (! empty($this->request->owner_id)) {
            $ownerId = $this->request->owner_id;
        }
        if (! empty($this->request->collection_id)) {
            $collectionId = $this->request->collection_id;
        }
        if (! empty($this->request->collection_status)) {
            $collectionStatus = $this->request->collection_status;
        }
        if (isset($this->request->collection_category)) {
            $collectionCategory = $this->request->collection_category;
        }
        if (isset($this->request->collection_tags)) {
            $collectionTags = $this->request->collection_tags;
        }
        if (isset($this->request->collection_content_id)) {
            $collectionContentId = $this->request->collection_content_id;
        }
        if (! empty($this->request->types)) {
            $types = $this->request->types;
        }
        if (isset($this->request->category)) {
            $category = $this->request->category;
        }
        if (isset($this->request->tags)) {
            $tags = $this->request->tags;
        }
        if (! empty($this->request->ocs_compatibility)) {
            $ocsCompatibility = $this->request->ocs_compatibility;
        }
        if (isset($this->request->content_id)) {
            $contentId = $this->request->content_id;
        }
        if (! empty($this->request->search)) {
            $search = $this->request->search;
        }
        if (! empty($this->request->ids)) {
            $ids = $this->request->ids;
        }
        if (! empty($this->request->client_id) && ! empty($this->request->favoritesby)) {
            $favoriteIds = $this->_getFavoriteIds($this->request->client_id, $this->request->favoritesby);
            if (! $favoriteIds) {
                $this->response->setStatus(404);
                throw new Flooer_Exception('Not found', LOG_NOTICE);
            }
        }
        if (! empty($this->request->downloaded_timeperiod_begin)) {
            $downloadedTimeperiodBegin = $this->request->downloaded_timeperiod_begin;
        }
        if (! empty($this->request->downloaded_timeperiod_end)) {
            $downloadedTimeperiodEnd = $this->request->downloaded_timeperiod_end;
        }
        if (! empty($this->request->sort)) {
            $sort = $this->request->sort;
        }
        if (! empty($this->request->perpage) && $this->_isValidPerpageNumber($this->request->perpage)) {
            $perpage = $this->request->perpage;
        }
        if (! empty($this->request->page) && $this->_isValidPageNumber($this->request->page)) {
            $page = $this->request->page;
        }

        $files = $this->models->files->getFiles($originId, $status, $clientId, $ownerId, $collectionId, $collectionStatus, $collectionCategory, $collectionTags, $collectionContentId, $types, $category, $tags, $ocsCompatibility, $contentId, $search, $ids, $favoriteIds, $downloadedTimeperiodBegin, $downloadedTimeperiodEnd, $sort, $perpage, $page);

        if (! $files) {
            $this->response->setStatus(404);
            throw new Flooer_Exception('Not found', LOG_NOTICE);
        }

        $this->_setResponseContent('success', $files);
    }

    /**
     * @throws Flooer_Exception
     */
    public function getFile()
    {
        $id = null;

        if (! empty($this->request->id)) {
            $id = $this->request->id;
        }

        $file = $this->models->files->getFile($id);

        if (! $file) {
            $this->response->setStatus(404);
            throw new Flooer_Exception('Not found', LOG_NOTICE);
        }

        $this->_setResponseContent('success', ['file' => $file]);
    }

    /**
     * @param $element_name
     * @param $error_message
     *
     * @return bool
     */
    protected function testFileUpload($element_name, &$error_message): bool
    {
        if (! isset($_FILES[$element_name])) {
            $error_message = "No file upload with name '$element_name' in request.";

            return false;
        }
        $error = $_FILES[$element_name]['error'];

        // List at: http://php.net/manual/en/features.file-upload.errors.php
        if ($error != UPLOAD_ERR_OK) {
            switch ($error) {
                case UPLOAD_ERR_INI_SIZE:
                    $error_message = 'The uploaded file exceeds the upload_max_filesize directive in php.ini.';
                    break;

                case UPLOAD_ERR_FORM_SIZE:
                    $error_message = 'The uploaded file exceeds the MAX_FILE_SIZE directive that was specified in the HTML form.';
                    break;

                case UPLOAD_ERR_PARTIAL:
                    $error_message = 'The uploaded file was only partially uploaded.';
                    break;

                case UPLOAD_ERR_NO_FILE:
                    $error_message = 'No file was uploaded.';
                    break;

                case UPLOAD_ERR_NO_TMP_DIR:
                    $error_message = 'Missing a temporary folder.';
                    break;

                case UPLOAD_ERR_CANT_WRITE:
                    $error_message = 'Failed to write file to disk.';
                    break;

                case UPLOAD_ERR_EXTENSION:
                    $error_message = 'A PHP extension interrupted the upload.';
                    break;

                default:
                    $error_message = 'Unknown error';
                    break;
            }

            return false;
        }

        $error_message = null;

        return true;
    }

    /**
     * @throws Flooer_Exception
     */
    public function postFile()
    {
        if (! $this->_isAllowedAccess()) {
            $this->response->setStatus(403);
            throw new Flooer_Exception('Forbidden', LOG_NOTICE);
        }

        $errors = [];
        if (! $this->request->client_id) {
            $errors['client_id'] = 'Required';
        }
        if (! $this->request->owner_id) {
            $errors['owner_id'] = 'Required';
        }
        /*
        if (!isset($_FILES['file'])) {
            $errors['file'] = 'Required';
        }
        else if (!empty($_FILES['file']['error'])) { // 0 = UPLOAD_ERR_OK
            $errors['file'] = $_FILES['file']['error'];
        }
        */
        // for hive files importing (Deprecated) ----------
        if (! isset($_FILES['file']) && ! isset($this->request->local_file_path)) {
            $errors['file'] = 'Required';
        }
        if (isset($_FILES['file']) && ! empty($_FILES['file']['error'])) { // 0 = UPLOAD_ERR_OK
            $errors['file'] = $_FILES['file']['error'];
        }
        // ------------------------------------------------

        if ($errors) {
            $this->response->setStatus(400);
            $this->_setResponseContent('error', [
                'message' => 'Validation error',
                'errors'  => $errors,
            ]);

            return;
        }

        $file = $this->processFileUpload();

        $this->_setResponseContent('success', ['file' => $file]);
    }

    /**
     * @return Flooer_Db_Table_Row|null
     * @throws Flooer_Exception
     */
    private function processFileUpload(): ?Flooer_Db_Table_Row
    {
        $id = null; // Auto generated
        $originId = null; // Auto generated
        $active = 1;
        $clientId = null;
        $ownerId = null;
        $collectionId = null;
        $name = null; // Auto generated
        $type = null; // Auto detect
        $size = null; // Auto detect
        $md5sum = null; // Auto detect
        $title = null; // Name as default
        $description = null;
        $category = null;
        $tags = null; // Comma-separated list
        $version = null;
        $ocsCompatible = 1;
        $contentId = null;
        $contentPage = null;

        $downloadedCount = 0; // for hive files importing (Deprecated)

        if (! empty($this->request->client_id)) {
            $clientId = $this->request->client_id;
        }
        if (! empty($this->request->owner_id)) {
            $ownerId = $this->request->owner_id;
        }
        if (! empty($this->request->collection_id)) {
            $collectionId = $this->request->collection_id;
        }
        if (isset($this->request->tags)) {
            $tags = strip_tags($this->request->tags);
        }
        if (isset($_FILES['file'])) {
            if (! empty($_FILES['file']['name'])) {
                //$name = mb_substr(strip_tags(basename($_FILES['file']['name'])), 0, 200);
                $filter = new Filename(['beautify' => true]);
                $name = $filter->filter(basename($_FILES['file']['name']));
            }
            if (! empty($_FILES['file']['tmp_name'])) {
                $info = new finfo(FILEINFO_MIME_TYPE);
                $type = $info->file($_FILES['file']['tmp_name']);
                if (! $type) {
                    $type = 'application/octet-stream';
                }
                $md5sum = md5_file($_FILES['file']['tmp_name']);
            }
            if (! empty($_FILES['file']['size'])) {
                $size = $_FILES['file']['size'];
            }
        } else { // alternative application path when user uploads an url
            if (isset($this->request->local_file_path)) {
                if (! empty($this->request->local_file_path)) {
                    // $name = mb_substr(strip_tags(basename($this->request->local_file_path)), 0, 200);
                    $filter = new Filename(['beautify' => true]);
                    $name = $filter->filter(basename($this->request->local_file_path));
                    $externalUri = $this->_detectLinkInTags($tags);
                    if ($name == 'empty' && ! empty($externalUri)) {
                        $fileAttribs = $this->getRemoteFileInfo($externalUri);
                        $size = isset($fileAttribs['fileSize']) ? (int)$fileAttribs['fileSize'] : 0;
                        $this->logWithRequestId(__METHOD__ . " - file size detected: $size");

                        //$data = get_headers($externalUri, true);
                        //$size = isset($data['Content-Length']) ? (int)$data['Content-Length'] : 0;

                        $type = $this->_detectMimeTypeFromUri($externalUri);
                        if (0 >= $size) {
                            $size = $this->_detectFilesizeFromUri($externalUri);
                            $this->logWithRequestId(__METHOD__ . " - file size detected: $size");
                        }
                    } else {
                        $info = new finfo(FILEINFO_MIME_TYPE);
                        $type = $info->file($this->request->local_file_path);
                        if (! $type) {
                            $type = 'application/octet-stream';
                        }
                        $size = filesize($this->request->local_file_path);
                    }
                }
                if (! empty($this->request->local_file_name)) {
                    //$name = mb_substr(strip_tags(basename($this->request->local_file_name)), 0, 200);
                    $filter = new Filename(['beautify' => true]);
                    $name = $filter->filter(basename($this->request->local_file_name));
                }
            }
        }
        if (! empty($this->request->title)) {
            $title = mb_substr(strip_tags($this->request->title), 0, 200);
        }
        if (isset($this->request->description)) {
            $description = strip_tags($this->request->description);
        }
        if (isset($this->request->category)) {
            $category = mb_substr(strip_tags($this->request->category), 0, 64);
        }
        if (isset($this->request->version)) {
            $version = mb_substr(strip_tags($this->request->version), 0, 64);
        }
        if (isset($this->request->ocs_compatible)) {
            if ($this->request->ocs_compatible == 1) {
                $ocsCompatible = 1;
            } else {
                if ($this->request->ocs_compatible == 0) {
                    $ocsCompatible = 0;
                }
            }
        }
        if (isset($this->request->content_id)) {
            $contentId = $this->request->content_id;
        }
        if (! empty($this->request->content_page)) {
            $contentPage = $this->request->content_page;
        }
        // for hive files importing (Deprecated) ----------
        if (! empty($this->request->downloaded_count)) {
            $downloadedCount = intval($this->request->downloaded_count);
        }
        // ------------------------------------------------


        // Get ID3 tags in the file. 'getid3' may not work on network storage
        $this->logWithRequestId(__METHOD__ . " - \$FILES: " . print_r($_FILES, true));
        $id3Tags = $this->_getId3Tags($type, $_FILES['file']['tmp_name'], $_FILES['file']['name']);

        //check if it is a zynthbox file and validate tags
        if ($this->isZynthboxFile((array)$_FILES['file'], $type, $id3Tags)) {
            $sketchChecker = new Zynthbox\SketchChecker();
            $result = $sketchChecker->validate($_FILES['file']['tmp_name'], $_FILES['file']['name'], $id3Tags);
            if (! $result['isValid']) {
                $this->response->setStatus(400);
                throw new Flooer_Exception($result['errorString'], LOG_ERR);
            }
            if (isset($result['suggestedTags'])) {
                $tags = $this->addTags($tags, $result['suggestedTags']);
            }
        }

        $fileSystemAdapter = new FilesystemAdapter($this->appConfig);
//        $fileSystemAdapter = new \Ocs\Storage\S3Adapter($this->appConfig);

        // Prepare to append the file to collection
        $collectionName = null;
        $collectionData = [];
        if ($collectionId) {
            // Get specified collection and check owner and client
            $collection = $this->models->collections->$collectionId;
            if (! $collection || $collection->client_id != $clientId || $collection->owner_id != $ownerId) {
                $this->response->setStatus(403);
                throw new Flooer_Exception('Forbidden', LOG_NOTICE);
            }
            $collectionName = $collection->name;
            // add file count and size
            $collectionData = ['files' => $collection->files + 1,
                                    'size'  => $collection->size + $size,];
        } else {
            // Prepare new collection
            $collectionId = $this->models->collections->generateId();
            $collectionActive = 1;
            $collectionName = $collectionId;
            $collectionTitle = $collectionName;
            $collectionDescription = null;
            $collectionCategory = null;
            $collectionTags = null;
            $collectionVersion = null;
            $collectionContentId = null;
            $collectionContentPage = null;

            $collectionPath = $this->appConfig->general['filesDir'] . DIRECTORY_SEPARATOR . $collectionName;
            if (! $fileSystemAdapter->testAndCreate($collectionPath)) {
                $this->response->setStatus(500);
                throw new Flooer_Exception('Failed to create new collection path: ' . $collectionPath, LOG_ALERT);
            }
            $collectionData = ['active'       => $collectionActive,
                                    'client_id'    => $clientId,
                                    'owner_id'     => $ownerId,
                                    'name'         => $collectionName,
                                    'files'        => 1,
                                    'size'         => $size,
                                    'title'        => $collectionTitle,
                                    'description'  => $collectionDescription,
                                    'category'     => $collectionCategory,
                                    'tags'         => $collectionTags,
                                    'version'      => $collectionVersion,
                                    'content_id'   => $collectionContentId,
                                    'content_page' => $collectionContentPage,];
        }

        $id = $this->models->files->generateId();
        $originId = $id;
        $collectionPath = $this->appConfig->general['filesDir'] . DIRECTORY_SEPARATOR . $collectionName;
        $name = $fileSystemAdapter->fixFilename($name, $collectionPath);
        if (! $title) {
            $title = mb_substr(strip_tags($name), 0, 200);
        }

        // Save the uploaded file
        $pathFile = $collectionPath . DIRECTORY_SEPARATOR . $name;
        $this->logWithRequestId(__METHOD__ . ' - check general storage path exists: ' . $collectionPath . ' :: ' . (is_dir($collectionPath) ? 'true' : 'false'));
        if (empty($this->request->local_file_path) && ! $fileSystemAdapter->moveUploadedFile($_FILES['file']['tmp_name'], $pathFile)) {
            $this->response->setStatus(500);
            throw new Flooer_Exception('Failed to save the file: ' . $_FILES['file']['tmp_name'] . ' --> ' . $pathFile, LOG_ALERT);
        }
        if (! empty($this->request->local_file_path) && ! $fileSystemAdapter->copyFile($this->appConfig->general['filesDir'] . '/empty', $pathFile)) {
            $this->response->setStatus(500);
            throw new Flooer_Exception('Failed to copy the empty dummy file (' . $this->appConfig->general['filesDir'] . '/empty' . ') to destination: ' . $pathFile, LOG_ALERT);
        }
        // Add/Update the collection
        $this->models->collections->$collectionId = $collectionData;

        // Add the file
        $this->models->files->$id = ['origin_id'        => $originId,
                                          'active'           => $active,
                                          'client_id'        => $clientId,
                                          'owner_id'         => $ownerId,
                                          'collection_id'    => $collectionId,
                                          'name'             => $name,
                                          'type'             => $type,
                                          'size'             => $size,
                                          'md5sum'           => $md5sum,
                                          'title'            => $title,
                                          'description'      => $description,
                                          'category'         => $category,
                                          'tags'             => $tags,
                                          'version'          => $version,
                                          'ocs_compatible'   => $ocsCompatible,
                                          'content_id'       => $contentId,
                                          'content_page'     => $contentPage,
                                          'downloaded_count' => $downloadedCount];

        // Add the media
        if ($id3Tags) {
            $this->_addMedia($id3Tags, $clientId, $ownerId, $collectionId, $id, $name);
        }

        return $this->models->files->getFile($id);
    }

    private function _getId3Tags($filetype, $fileTmpPath)
    {
        // NOTE: getid3 may not work for a files in a network storage.
        $id3Tags = null;
        if (strpos($filetype, 'audio/') !== false || strpos($filetype, 'video/') !== false || strpos($filetype, 'application/ogg') !== false) {
            $getID3 = new getID3();
            $id3Tags = $getID3->analyze($fileTmpPath);
            getid3_lib::CopyTagsToComments($id3Tags);
        }

        return $id3Tags;
    }

    private function _addMedia(array $id3Tags, $clientId, $ownerId, $collectionId, $fileId, $defaultTitle)
    {
        // Get artist id or add new one
        $artistName = 'Unknown';
        if (isset($id3Tags['comments']['artist'][0]) && $id3Tags['comments']['artist'][0] != '') {
            $artistName = mb_substr(strip_tags($id3Tags['comments']['artist'][0]), 0, 255);
        }
        $artistId = $this->models->media_artists->getId($clientId, $artistName);
        if (! $artistId) {
            $artistId = $this->models->media_artists->generateId();
            $this->models->media_artists->$artistId = ['client_id' => $clientId,
                                                            'name'      => $artistName,];
        }

        // Get album id or add new one
        $albumName = 'Unknown';
        if (isset($id3Tags['comments']['album'][0]) && $id3Tags['comments']['album'][0] != '') {
            $albumName = mb_substr(strip_tags($id3Tags['comments']['album'][0]), 0, 255);
        }
        $albumId = $this->models->media->getAlbumId($clientId, $artistName, $albumName);
        if (! $albumId) {
            $albumId = $this->models->media_albums->generateId();
            $this->models->media_albums->$albumId = ['client_id' => $clientId,
                                                          'name'      => $albumName,];
        }

        // Add the media
        $mediaData = ['client_id'        => $clientId,
                           'owner_id'         => $ownerId,
                           'collection_id'    => $collectionId,
                           'file_id'          => $fileId,
                           'artist_id'        => $artistId,
                           'album_id'         => $albumId,
                           'title'            => $defaultTitle,
                           'genre'            => null,
                           'track'            => null,
                           'creationdate'     => null,
                           'bitrate'          => 0,
                           'playtime_seconds' => 0,
                           'playtime_string'  => 0,];
        if (isset($id3Tags['comments']['title'][0]) && $id3Tags['comments']['title'][0] != '') {
            $mediaData['title'] = mb_substr(strip_tags($id3Tags['comments']['title'][0]), 0, 255);
        }
        if (! empty($id3Tags['comments']['genre'][0])) {
            $mediaData['genre'] = mb_substr(strip_tags($id3Tags['comments']['genre'][0]), 0, 64);
        }
        if (! empty($id3Tags['comments']['track_number'][0])) {
            $mediaData['track'] = mb_substr(strip_tags($id3Tags['comments']['track_number'][0]), 0, 5);
        }
        if (! empty($id3Tags['comments']['creationdate'][0])) {
            $mediaData['creationdate'] = mb_substr(strip_tags($id3Tags['comments']['creationdate'][0]), 0, 4);
        }
        if (! empty($id3Tags['bitrate'])) {
            $mediaData['bitrate'] = mb_substr(strip_tags($id3Tags['bitrate']), 0, 11);
        }
        if (! empty($id3Tags['playtime_seconds'])) {
            $mediaData['playtime_seconds'] = mb_substr(strip_tags($id3Tags['playtime_seconds']), 0, 11);
        }
        if (! empty($id3Tags['playtime_string'])) {
            $mediaData['playtime_string'] = mb_substr(strip_tags($id3Tags['playtime_string']), 0, 8);
        }

        $mediaId = $this->models->media->generateId();
        $this->models->media->$mediaId = $mediaData;

        // Save the album cover
        if (! empty($id3Tags['comments']['picture'][0]['data'])) {
            $image = imagecreatefromstring($id3Tags['comments']['picture'][0]['data']);
            if ($image !== false) {
                imagejpeg($image, $this->appConfig->general['thumbnailsDir'] . '/album_' . $albumId . '.jpg', 75);
            }
        }
    }

    /**
     * @throws Flooer_Exception
     */
    public function putFile()
    {
        if (! $this->_isAllowedAccess()) {
            $this->response->setStatus(403);
            throw new Flooer_Exception('Forbidden', LOG_NOTICE);
        }

        $errors = [];
        if (! empty($_FILES['file']['error'])) { // 0 = UPLOAD_ERR_OK
            $errors['file'] = $_FILES['file']['error'];
        }
        if ($errors) {
            $this->response->setStatus(400);
            $this->_setResponseContent('error', [
                'message' => 'File upload error',
                'errors'  => $errors,
            ]);

            return;
        }
        $errors = [];
        if (! $this->request->id) {
            $errors['id'] = 'Required';
        }
        if (! $this->request->client_id) {
            $errors['client_id'] = 'Required';
        }
        if ($errors) {
            $this->response->setStatus(400);
            $this->_setResponseContent('error', [
                'message' => 'Validation error',
                'errors'  => $errors,
            ]);

            return;
        }

        $file = $this->processFileUpdate();

        $this->_setResponseContent('success', ['file' => $file]);
    }

    /**
     * @return Flooer_Db_Table_Row|null
     * @throws Flooer_Exception
     */
    protected function processFileUpdate(): ?Flooer_Db_Table_Row
    {
        $id = null;
        $title = null;
        $description = null;
        $category = null;
        $tags = null; // Comma-separated list
        $version = null;
        $ocsCompatible = null;
        $contentId = null;
        $contentPage = null;

        if (! empty($this->request->id)) {
            $id = $this->request->id;
        }
        if (! empty($this->request->title)) {
            $title = mb_substr(strip_tags($this->request->title), 0, 200);
        }
        if (isset($this->request->description)) {
            $description = strip_tags($this->request->description);
        }
        if (isset($this->request->category)) {
            $category = mb_substr(strip_tags($this->request->category), 0, 64);
        }
        if (isset($this->request->tags)) {
            $tags = strip_tags($this->request->tags);
        }
        if (isset($this->request->version)) {
            $version = mb_substr(strip_tags($this->request->version), 0, 64);
        }
        if (isset($this->request->ocs_compatible)) {
            if ($this->request->ocs_compatible == 1) {
                $ocsCompatible = 1;
            } else {
                if ($this->request->ocs_compatible == 0) {
                    $ocsCompatible = 0;
                }
            }
        }
        if (isset($this->request->content_id)) {
            $contentId = $this->request->content_id;
        }
        if (! empty($this->request->content_page)) {
            $contentPage = $this->request->content_page;
        }

        $file = $this->models->files->$id;

        if (! $file) {
            $this->response->setStatus(404);
            throw new Flooer_Exception('Not found', LOG_NOTICE);
        } else {
            // There were error messages from users that there were problems with the file upload. It seems that the script in the web browser tried to update a file that was no longer active. Why is this?
            if (! $file->active || $file->client_id != $this->request->client_id) {
                $this->response->setStatus(403);
                throw new Flooer_Exception('Forbidden', LOG_NOTICE);
            }
        }

        // If new file has uploaded,
        // remove old file and replace to the new file with new file id
        if (isset($_FILES['file'])) {
            $id = null;
            $originId = $file->origin_id;
            $active = 1;
            $clientId = $file->client_id;
            $ownerId = $file->owner_id;
            $collectionId = $file->collection_id;
            $name = null; // Auto generated
            $type = null; // Auto detect
            $size = null; // Auto detect
            $md5sum = null; // Auto detect

            $downloadedCount = 0; // for hive files importing (Deprecated)

            if (! empty($_FILES['file']['name'])) {
                //$name = mb_substr(strip_tags(basename($_FILES['file']['name'])), 0, 200);
                $filter = new Filename(['beautify' => true]);
                $name = $filter->filter(basename($_FILES['file']['name']));
            }
            if (! empty($_FILES['file']['tmp_name'])) {
                $info = new finfo(FILEINFO_MIME_TYPE);
                $type = $info->file($_FILES['file']['tmp_name']);
                $md5sum = md5_file($_FILES['file']['tmp_name']);
                if (! $type) {
                    $type = 'application/octet-stream';
                }
            }
            if (! empty($_FILES['file']['size'])) {
                $size = $_FILES['file']['size'];
            }

            if ($description === null) {
                $description = $file->description;
            }
            if ($category === null) {
                $category = $file->category;
            }
            if ($tags === null) {
                $tags = $file->tags;
            }
            if ($version === null) {
                $version = $file->version;
            }
            if ($ocsCompatible === null) {
                $ocsCompatible = $file->ocs_compatible;
            }
            if ($contentId === null) {
                $contentId = $file->content_id;
            }
            if ($contentPage === null) {
                $contentPage = $file->content_page;
            }

            // Get ID3 tags in the file. 'getid3' may not work on a network storage
            $id3Tags = $this->_getId3Tags($type, $_FILES['file']['tmp_name']);

            //check if it is a zynthbox file and validate tags
            if ($this->isZynthboxFile((array)$_FILES['file'], $type, $id3Tags)) {
                $sketchChecker = new Zynthbox\SketchChecker();
                $result = $sketchChecker->validate($_FILES['file']['tmp_name'], $_FILES['file']['name'], $id3Tags);
                if (! $result['isValid']) {
                    $this->response->setStatus(400);
                    throw new Flooer_Exception($result['errorString'], LOG_ERR);
                }
                if (isset($result['suggestedTags'])) {
                    $tags = $this->addTags($tags, $result['suggestedTags']);
                }
            }

            $fileSystemAdapter = new FilesystemAdapter($this->appConfig);
//            $fileSystemAdapter = new S3Adapter($this->appConfig);

            // Remove old file
            $this->_removeFile($file);

            // Prepare to append the file to collection
            $collection = $this->models->collections->$collectionId;
            $collectionName = $collection->name;
            $collectionData = ['files' => $collection->files + 1,
                                    'size'  => $collection->size + $size,];

            $id = $this->models->files->generateId();
            $collectionPath = $this->appConfig->general['filesDir'] . DIRECTORY_SEPARATOR . $collectionName;
            $name = $fileSystemAdapter->fixFilename($name, $collectionPath);
            if (! $title) {
                $title = mb_substr(strip_tags($name), 0, 200);
            }

            // Save the uploaded file
            if (! $fileSystemAdapter->moveUploadedFile($_FILES['file']['tmp_name'], $collectionPath . DIRECTORY_SEPARATOR . $name)) {
                $this->response->setStatus(500);
                throw new Flooer_Exception('Failed to save the file', LOG_ALERT);
            }

            // Add the file
            $this->models->files->$id = ['origin_id'        => $originId,
                                              'active'           => $active,
                                              'client_id'        => $clientId,
                                              'owner_id'         => $ownerId,
                                              'collection_id'    => $collectionId,
                                              'name'             => $name,
                                              'type'             => $type,
                                              'size'             => $size,
                                              'md5sum'           => $md5sum,
                                              'title'            => $title,
                                              'description'      => $description,
                                              'category'         => $category,
                                              'tags'             => $tags,
                                              'version'          => $version,
                                              'ocs_compatible'   => $ocsCompatible,
                                              'content_id'       => $contentId,
                                              'content_page'     => $contentPage,
                                              'downloaded_count' => $downloadedCount
                                              // for hive files importing (Deprecated)
            ];

            // Update the collection
            $this->models->collections->$collectionId = $collectionData;

            // Add the media
            if ($id3Tags) {
                $this->_addMedia($id3Tags, $clientId, $ownerId, $collectionId, $id, $name);
            }
        } // Update only file information
        else {
            $updata = [];

            if ($title !== null) {
                $updata['title'] = $title;
            }
            if ($description !== null) {
                $updata['description'] = $description;
            }
            if ($category !== null) {
                $updata['category'] = $category;
            }
            if ($tags !== null) {
                $updata['tags'] = $tags;
            }
            if ($version !== null) {
                $updata['version'] = $version;
            }
            if ($ocsCompatible !== null) {
                $updata['ocs_compatible'] = $ocsCompatible;
            }
            if ($contentId !== null) {
                $updata['content_id'] = $contentId;
            }
            if ($contentPage !== null) {
                $updata['content_page'] = $contentPage;
            }

            $this->models->files->$id = $updata;
        }

        return $this->models->files->getFile($id);
    }

    /**
     * @throws Flooer_Exception
     */
    private function _removeFile(Flooer_Db_Table_Row &$file)
    {
        // Please be care the remove process in Collections::deleteCollection()

        $id = $file->id;

        $collectionId = $file->collection_id;
        $collection = $this->models->collections->$collectionId;
        $fileSystemAdapter = new FilesystemAdapter($this->appConfig);
//        $fileSystemAdapter = new S3Adapter($this->appConfig);

        $trashDir = $this->appConfig->general['filesDir'] . DIRECTORY_SEPARATOR . $collection->name . '/.trash';
        $this->logWithRequestId(__METHOD__ . ' - test trash dir exists: ' . $trashDir . ' :: ' . (is_dir($trashDir) ? 'true' : 'false'));
        if (! $fileSystemAdapter->testAndCreate($trashDir)) {
            $this->response->setStatus(500);
            throw new Flooer_Exception('Failed to create trash dir ' . $trashDir, LOG_ALERT);
        }
        $from = $this->appConfig->general['filesDir'] . DIRECTORY_SEPARATOR . $collection->name . DIRECTORY_SEPARATOR . $file->name;
        if (is_file($from)) {
            if (! $fileSystemAdapter->moveFile($from, $trashDir . '/' . $id . '-' . $file->name)) {
                $this->response->setStatus(500);
                throw new Flooer_Exception('Failed to remove the file ' . $from, LOG_ALERT);
            }
        } else {
            $this->logWithRequestId(__METHOD__ . ' - File could not be found. But we continue and set file inactive in the database. ' . $from, LOG_WARNING);
        }

        $this->models->files->$id = ['active' => 0];
        //$this->models->files_downloaded->deleteByFileId($id);
        $this->models->favorites->deleteByFileId($id);
        $this->models->media->deleteByFileId($id);
        $this->models->media_played->deleteByFileId($id);

        $this->models->collections->$collectionId = [
            'files' => $collection->files - 1,
            'size'  => $collection->size - $file->size,
        ];
    }

    /**
     * @param $name
     * @param $collectionName
     *
     * @return mixed|string
     * @deprecated
     */
    private function _fixFilename($name, $collectionName)
    {
        if (is_file($this->appConfig->general['filesDir'] . '/' . $collectionName . '/' . $name)) {
            $fix = date('YmdHis');
            if (preg_match("/^([^.]+)(\..+)/", $name, $matches)) {
                $name = $matches[1] . '-' . $fix . $matches[2];
            } else {
                $name = $name . '-' . $fix;
            }
        }

        return $name;
    }

    /**
     * @throws Flooer_Exception
     */
    public function deleteFile()
    {
        if (! $this->_isAllowedAccess()) {
            $this->response->setStatus(403);
            throw new Flooer_Exception('Forbidden', LOG_NOTICE);
        }

        $id = null;

        if (! empty($this->request->id)) {
            $id = $this->request->id;
        }

        $file = $this->models->files->$id;

        if (! $file) {
            $this->response->setStatus(404);
            throw new Flooer_Exception('Not found', LOG_NOTICE);
        } else {
            if (! $file->active || $file->client_id != $this->request->client_id) {
                $this->response->setStatus(403);
                throw new Flooer_Exception('Forbidden', LOG_NOTICE);
            }
        }

        $this->_removeFile($file);

        $this->_setResponseContent('success');
    }

    /**
     * @throws Flooer_Exception
     * @deprecated
     */
    public function headDownloadfile() // Deprecated
    {
        // This is alias for HEAD /files/download
        $this->headDownload();
    }

    /**
     * @throws Flooer_Exception
     */
    public function headDownload()
    {
        $this->getDownload(true);
    }

    /**
     * @throws Flooer_Exception
     */
    public function getDownload($headeronly = false)
    {
        $id = null;
        $as = null;
        $userId = null;
        $hashGiven = null;
        $validUntil = null;
        $isFromOcsApi = false;
        $isFilepreview = false;

        $linkType = null;

        $fp = null;
        $ip = null;
        $payload = null;
        $payloadHash = null;

        $jti = null;     // unique token id (nonce) minted by the store; keys the server-side anti-replay state
        $iat = null;     // token issued-at
        $exp = null;     // token hard expiry (recency bound); falls back to legacy 't'
        $storeIp = null; // IP the store saw at render time (soft binding only)

        if (! empty($this->request->j)) {
            require_once '../../library/JWT.php';
            $payload = JWT::decode($this->request->j, $this->appConfig->general['jwt_secret'], true);
            $payloadHash = sha1($this->request->j);
            $id = isset($payload->id) ? $payload->id : null;
            $hashGiven = isset($payload->s) ? $payload->s : null;
            $validUntil = isset($payload->t) ? $payload->t : null;
            $userId = isset($payload->u) ? $payload->u : null;
            $linkType = isset($payload->lt) ? $payload->lt : null;
            $isFilepreview = ($linkType === 'filepreview') ? true : false;
            $fp = isset($payload->stfp) ? $payload->stfp : null;
            $ip = isset($payload->stip) ? $payload->stip : null; //TODO: set ip from request if null
            $as = isset($payload->as) ? $payload->as : null;
            $isFromOcsApi = (isset($payload->o) and ($payload->o == 1));
            $jti = isset($payload->jti) ? $payload->jti : null;
            $iat = isset($payload->iat) ? $payload->iat : null;
            $exp = isset($payload->exp) ? $payload->exp : null;
            $storeIp = isset($payload->stip) ? $payload->stip : null;
        }
        if (! empty($this->request->id)) {
            $id = $this->request->id;
        }
        if (! empty($this->request->as)) {
            $as = $this->request->as;
        }
        if (! empty($this->request->u)) {
            $userId = $this->request->u;
        }
        if (! empty($this->request->s)) {
            $hashGiven = $this->request->s;
        }
        if (! empty($this->request->t)) {
            $validUntil = $this->request->t;
        }
        if (! empty($this->request->o)) {
            $isFromOcsApi = ($this->request->o == 1);
        }
        if (! empty($this->request->lt)) {
            $linkType = $this->request->lt;
            if ($linkType === 'filepreview') {
                $isFilepreview = true;
            }
        }

        // if $as = origin || latest then overwrite the file id
        if ($id && $as) {
            $id = $this->models->files->getFileId($id, $as);
        }

        $file = $this->models->files->$id;
        if (! $file) {
            $this->response->setStatus(404);
            throw new Flooer_Exception('Not found', LOG_NOTICE);
        }

        $collectionId = $file->collection_id;

        $salt = $this->_getDownloadSecret($file->client_id);
        $hash = hash('sha512', $salt . $collectionId . $validUntil);

        // Stable per-token identity for the server-side anti-replay state.
        // Prefer the minted nonce 'jti'; fall back to sha1(jwt) for legacy JWT links,
        // and to the signature+expiry for legacy query-parameter links.
        $tokenId = $jti ?: $payloadHash;
        if (! $tokenId) {
            $tokenId = sha1(($hashGiven ?? '') . ':' . ($validUntil ?? ''));
        }
        // Token hard expiry: new 'exp' claim, fall back to legacy 't' (validUntil).
        $linkExp = $exp ?: $validUntil;

        $agent = null;
        if (isset($_SERVER)) {
            $agent = $_SERVER['HTTP_USER_AGENT'] ?? 'unidentified';
        }

        // Log
        $this->logWithRequestId("Prepare Download (collection: $file->collection_id; file: $file->id; isFilePreview: $isFilepreview; agent: $agent; remote ip: {$this->getRemoteIpAddress()};  request uri: {$_SERVER['REQUEST_URI']})", LOG_NOTICE);

        //Save all(!) download requests, but not for preview downloads
        //remark: I really don't understand why we keep all this shit (20210125 alex)
        $ref = null;
        if (false == $isFilepreview) {
            $data = ['client_id'     => $file->client_id,
                          'owner_id'      => $file->owner_id,
                          'collection_id' => $file->collection_id,
                          'file_id'       => $file->id,
                          'user_id'       => $userId,
                          'link_type'     => $linkType,
                          'source'        => 'OCS-Webserver',
                          'referer'       => $ref,
                          'user_agent'    => $agent,];
            // if request comes from api then overwrite some details
            if ($isFromOcsApi) {
                $ref = 'OCS-API';
                $data['referer'] = $ref;
                $data['source'] = $ref;
            }

            try {
                //$downloadedId = $this->models->files_downloaded_all->generateId();
                $downloadedId = $this->models->files_downloaded_all->generateNewId();
                $this->models->files_downloaded_all->$downloadedId = $data;
            } catch (Exception $exc) {
                //echo $exc->getTraceAsString();
                $this->logWithRequestId("ERROR saving Download Data to DB: {$exc->getMessage()} :: {$exc->getTraceAsString()}", LOG_ERR);
            }
        }

        // check preconditions
        if ($hashGiven != $hash) {
            // Log
            $this->logWithRequestId("Download hash invalid (file: $file->id; hash: $hash; hashGiven: $hashGiven; )", LOG_NOTICE);
            $this->response->setStatus(400);
            $this->_setResponseContent('error', ['message' => 'link invalid']);

            return;
        }
        $now = time();
        $maxLinkAge = $this->_dlConfig('max_link_age', self::MAX_LINK_AGE);

        // Hard recency/expiry: token must not be expired. This is the "was recently on the store"
        // proof and kills old bookmarked/shared links.
        if ($linkExp && $now > (int)$linkExp) {
            $this->logWithRequestId("Download expired (file: $file->id; exp: $linkExp; now: $now; token: $tokenId)", LOG_NOTICE);
            $this->response->setStatus(410);
            $this->_setResponseContent('error', ['message' => 'link expired']);

            return;
        }
        // Sanity cap against mis-issued (near-)eternal links (only when both iat and exp are present).
        if ($iat && $linkExp && ((int)$linkExp - (int)$iat) > $maxLinkAge) {
            $this->logWithRequestId("Download link lifetime exceeds allowed max (file: $file->id; iat: $iat; exp: $linkExp; max: $maxLinkAge)", LOG_NOTICE);
            $this->response->setStatus(400);
            $this->_setResponseContent('error', ['message' => 'link invalid']);

            return;
        }

        // Soft IP binding: never reject (mobile/NAT/roaming break hard binding), only flag mismatches.
        if ($storeIp && $storeIp !== $this->getRemoteIpAddress()) {
            $this->logWithRequestId("Download IP mismatch (soft) (file: $file->id; token: $tokenId; storeIp: $storeIp; remoteIp: {$this->getRemoteIpAddress()})", LOG_NOTICE);
        }

        // Coarse per-IP safety net against mass scraping (high limit, NAT-tolerant).
        $ipBan = $this->_ipRateLimited($this->getRemoteIpAddress());
        if ($ipBan['blocked']) {
            $this->logWithRequestId("IP safety limit hit (file: $file->id; remote ip: {$this->getRemoteIpAddress()})", LOG_NOTICE);
            $this->response->setStatus(429);
            $this->response->setHeader('Retry-After', $ipBan['retry_after']);
            $this->response->setHeader('X-RateLimit-Limit', $this->_dlConfig('ip_safety_limit', self::IP_SAFETY_LIMIT));
            $this->response->setHeader('X-RateLimit-Remaining', 0);
            $this->response->setHeader('X-RateLimit-Reset', $ipBan['retry_after']);
            $this->_setResponseContent('error', ['message' => 'too many requests', 'retry_after' => $ipBan['retry_after']]);

            return;
        }

        // Click-clock: the download window starts on the FIRST click of this token, not at
        // render time. A page left open for hours still works (bounded only by $linkExp),
        // but once activated the link lives for a short window and is single-use-ish.
        if (! $this->_withinActivationWindow($tokenId)) {
            $this->logWithRequestId("Download link consumed - activation window elapsed (file: $file->id; token: $tokenId)", LOG_NOTICE);
            $this->response->setStatus(410);
            $this->_setResponseContent('error', ['message' => 'link expired']);

            return;
        }

        // Per-token serve limit: allow a few serves (resume/retry/mirror) within the window,
        // but block re-use to inflate download counts or bulk-fetch via one link.
        $serveCount = $this->_registerServe($tokenId);
        $maxServes = $this->_dlConfig('max_serves_per_token', self::MAX_SERVES_PER_TOKEN);
        if ($serveCount > $maxServes) {
            $retryAfter = $this->_dlConfig('activation_window', self::ACTIVATION_WINDOW);
            $this->logWithRequestId("Too many serves for one token (file: $file->id; token: $tokenId; count: $serveCount)", LOG_NOTICE);
            $this->response->setStatus(429);
            $this->response->setHeader('Retry-After', $retryAfter);
            $this->response->setHeader('X-RateLimit-Limit', $maxServes);
            $this->response->setHeader('X-RateLimit-Remaining', 0);
            $this->response->setHeader('X-RateLimit-Reset', $retryAfter);
            $this->_setResponseContent('error', ['message' => 'too many requests', 'retry_after' => $retryAfter]);

            return;
        }
        // Only the first serve of a token counts as a unique download for public stats.
        $isUniqueDownload = ($serveCount === 1);


        // incoming Link is ok, go on and check collection and file
        $collection = $this->models->collections->$collectionId;
        if (! $collection) {
            $this->logWithRequestId("Collection not found (collection id: $collectionId; file: $file->id;  )", LOG_NOTICE);
            $this->response->setStatus(404);
            throw new Flooer_Exception('Not found', LOG_NOTICE);
        }

        // important note: When a collection is inactive, it means it is archived.
        if ($collection->active) {
            $collectionDir = $this->appConfig->general['filesDir'] . '/' . $collection->name;
//            $sendFileCollection = $collection->name;
        } else {
            $collectionDir = $this->appConfig->general['filesDir'] . '/.trash/' . $collection->id . '-' . $collection->name;
            $this->logWithRequestId("Collection inactive take it from trash (collection: $collection->id; file: $file->id; )", LOG_NOTICE);
//            $sendFileCollection = '.trash/' . $collection->id . '-' . $collection->name;
        }

        // important note: When a file is inactive, it means it is archived.
        if ($file->active) {
            $filePath = $collectionDir . '/' . $file->name;
//            $sendFilePath = 'data/files/' . $sendFileCollection . '/' . $file->name;
        } else {
            $filePath = $collectionDir . '/.trash/' . $file->id . '-' . $file->name;
            $this->logWithRequestId("File inactive take it from trash (file: $file->id; )", LOG_NOTICE);
//            $sendFilePath = 'data/files/' . $sendFileCollection . '/.trash/' . $file->id . '-' . $file->name;
        }

        $fileName = $file->name;
        $fileType = $file->type;
        $fileSize = $file->size;

        // If request URI ended with .zsync, make a response data as zsync data
        if (strtolower(substr($this->request->getUri(), -6)) == '.zsync') {
            // But don't make zsync for external URI
            if (! empty($this->_detectLinkInTags($file->tags))) {
                $this->response->setStatus(404);
                throw new Flooer_Exception('Not found. (request id: ' . $this->getRequestId() . ')', LOG_NOTICE);
            }

            $zsyncPath = $this->appConfig->general['zsyncDir'] . '/' . $file->id . '.zsync';
            if (! is_file($zsyncPath) && ! $this->_generateZsync($filePath, $zsyncPath, $fileName)) {
                $this->response->setStatus(500);
                throw new Flooer_Exception('Failed to generate zsync file. (request id: ' . $this->getRequestId() . ')', LOG_ERR);
            }

            $filePath = $zsyncPath;
            $fileName .= '.zsync';
            $fileType = 'application/x-zsync';
            $fileSize = filesize($zsyncPath);

            $this->_sendFile($filePath, $fileName, $fileType, $fileSize, true, $headeronly);
        }

        if (! $isFilepreview && ! $headeronly) {
            try {
                //$downloadedId = $this->models->files_downloaded->generateId();
                $downloadedId = $this->models->files_downloaded->generateNewId();
                $this->models->files_downloaded->$downloadedId = ['client_id'     => $file->client_id,
                                                                       'owner_id'      => $file->owner_id,
                                                                       'collection_id' => $file->collection_id,
                                                                       'file_id'       => $file->id,
                                                                       'user_id'       => $userId,
                                                                       'referer'       => $ref,];

                //save unique dataset
                if ($isUniqueDownload) {
                    $this->models->files->updateDownloadedStatus($file->id);

                    $downloadedId = $this->models->files_downloaded_unique->generateNewId();
                    $this->models->files_downloaded_unique->$downloadedId = ['client_id'     => $file->client_id,
                                                                                  'owner_id'      => $file->owner_id,
                                                                                  'collection_id' => $file->collection_id,
                                                                                  'file_id'       => $file->id,
                                                                                  'user_id'       => $userId,
                                                                                  'referer'       => $ref,];
                }

                // save download in impression table
//                $this->modelOcs->ocs_downloads->save(array('file_id' => $file->id,
//                                                           'ip'      => $ip,
//                                                           'fp'      => $fp,
//                                                           'u'       => $userId,));
            } catch (Exception $exc) {
                //echo $exc->getTraceAsString();
                $this->logWithRequestId("ERROR saving Download Data to DB: {$exc->getMessage()}", LOG_ERR);
                $this->response->setStatus(500);
                $this->_setResponseContent('error', ['message' => 'internal error' . " (id: {$this->getRequestId()})"]);

                return;
            }
        }

        // If external URI has set, redirect to it
        $externalUri = $this->_detectLinkInTags($file->tags);
        if (! empty($externalUri)) {
            $this->response->redirect($externalUri);
        }

//        if (getenv('MOD_X_ACCEL_REDIRECT_ENABLED') === 'on') {
//            $this->_xSendFile($sendFilePath, $filePath, $fileName, $fileType, $fileSize, true, $headeronly);
//        }

//        if (getenv('X_OCS_ACCEL_REDIRECT_ENABLED') === 'on') {
//            $this->_xSendFile($sendFilePath, $filePath, $fileName, $fileType, $fileSize, true, $headeronly);
//        }

        if (getenv('X_OCS_S3_DOWNLOAD_ENABLED') === 'on') {
            $this->logWithRequestId(__METHOD__ . ' - check storage for file: ' . $filePath . ' :: ' . (is_file($filePath) ? 'true' : 'false'));
            if (is_file($filePath)) {
                $sendFilePath = preg_replace("|^{$this->appConfig->general['basePath']}|", '', $filePath);
                $this->_s3SendFile($sendFilePath, $filePath, $fileName, $fileType, $fileSize, true, $headeronly, $this->appConfig->s3storage);
            } else // checks if the alternate storage contains the file. If it does, we continue with that file path.
            if ($this->appConfig->s3storage2) {
                $alternativeCollectionDir = rtrim($this->appConfig->s3storage2['basePath'], '/') . '/' . preg_replace("|^{$this->appConfig->general['basePath']}|", '', $this->appConfig->general['filesDir']) . '/' . $collection->name;
                $alternativeFilePath = $alternativeCollectionDir . DIRECTORY_SEPARATOR . $file->name;
                $sendFilePath = preg_replace("|^{$this->appConfig->s3storage2['basePath']}|", '', $alternativeFilePath);
                $this->logWithRequestId(__METHOD__ . ' - check alternative storage for file: ' . $alternativeFilePath . ' :: ' . (is_file($alternativeFilePath) ? 'true' : 'false'));
                if (is_file($alternativeFilePath)) {
                    $this->_s3SendFile($sendFilePath, $alternativeFilePath, $fileName, $fileType, $fileSize, true, $headeronly, $this->appConfig->s3storage2);
                }
            }
            $this->logWithRequestId(__METHOD__ . ' - file not found. ' . $filePath, LOG_ERR);
            $this->response->setStatus(500);
            $this->_setResponseContent('error', ['message' => 'file not found' . " (id: {$this->getRequestId()})"]);

            return;
        }

        $this->_sendFile($filePath, $fileName, $fileType, $fileSize, true, $headeronly);
    }

    /**
     * Read an integer setting from the optional [download] section of application.ini,
     * falling back to the given default when the section or key is absent/empty.
     *
     * @param string $key
     * @param int    $default
     *
     * @return int
     */
    private function _dlConfig(string $key, int $default): int
    {
        $cfg = $this->appConfig->download ?? null;
        if (is_array($cfg) && isset($cfg[$key]) && '' !== $cfg[$key]) {
            return (int)$cfg[$key];
        }

        return $default;
    }

    /**
     * Click-clock. The download window starts on the FIRST click of a token (recorded
     * server-side in Redis), not when the link was rendered on the store page. Returns
     * true while the token is still inside its activation window, false once elapsed.
     *
     * @param string $tokenId
     *
     * @return bool
     */
    private function _withinActivationWindow(string $tokenId): bool
    {
        if (! $this->redisCache) {
            return true;
        }

        $window = $this->_dlConfig('activation_window', self::ACTIVATION_WINDOW);
        $key = 'dl:act:' . $tokenId;

        $firstSeen = $this->redisCache->get($key);
        if (! $firstSeen) {
            $this->redisCache->set($key, time(), $window + 60);

            return true;
        }

        return (time() - (int)$firstSeen) <= $window;
    }

    /**
     * Count serves per token within the activation window and return the new count.
     * The first serve (count === 1) is the "unique" download that increments public stats.
     * Not strictly atomic (read-modify-write), consistent with the existing cache usage.
     *
     * @param string $tokenId
     *
     * @return int
     */
    private function _registerServe(string $tokenId): int
    {
        if (! $this->redisCache) {
            return 1;
        }

        $window = $this->_dlConfig('activation_window', self::ACTIVATION_WINDOW);
        $key = 'dl:cnt:' . $tokenId;

        $count = (int)$this->redisCache->get($key) + 1;
        $this->redisCache->set($key, $count, $window + 60);

        return $count;
    }

    /**
     * Coarse per-IP safety net against mass scraping. Fixed 1-minute buckets (no drift),
     * a high, NAT-tolerant limit. This is a last-resort guard, not the primary control.
     *
     * @param string $ip
     *
     * @return array{blocked: bool, retry_after: int}
     */
    private function _ipRateLimited(string $ip): array
    {
        if (! $this->redisCache) {
            return ['blocked' => false, 'retry_after' => 0];
        }

        $limit = $this->_dlConfig('ip_safety_limit', self::IP_SAFETY_LIMIT);
        $window = self::MIN_TIME;
        $bucket = (int)floor(time() / $window);
        $key = 'dl:ip:' . $ip . ':' . $bucket;

        $count = (int)$this->redisCache->get($key) + 1;
        $this->redisCache->set($key, $count, $window + 5);

        if ($count > $limit) {
            return ['blocked' => true, 'retry_after' => $window - (time() % $window)];
        }

        return ['blocked' => false, 'retry_after' => 0];
    }

    /**
     * @param string $sendFilePath
     * @param string $filePath
     * @param string $fileName
     * @param string $fileType
     * @param string $fileSize
     * @param bool   $attachment
     * @param bool   $headeronly
     */
    private function _xSendFile(
        string $sendFilePath,
        string $filePath,
        string $fileName,
        string $fileType,
        string $fileSize,
        bool $attachment = false,
        bool $headeronly = false
    ) {
        if (($headeronly) or (false == $this->appConfig->xsendfile['enabled'])) {
            $this->_sendFile($filePath, $fileName, $fileType, $fileSize, true, $headeronly);
        }

        $disposition = 'inline';
        if ($attachment) {
            $disposition = 'attachment';
        }

        $this->response->setHeader('Content-Type', $fileType);
        $this->response->setHeader('Content-Length', $fileSize);
        $this->response->setHeader('Content-Disposition', $disposition . '; filename="' . $fileName . '"');
        $path = $this->appConfig->xsendfile['pathPrefix'] . $sendFilePath;
        if (boolval($this->appConfig->awss3['enabled'])) {
            $signedUrl = $this->generateSignedDownloadUrl($sendFilePath, $this->appConfig->awss3);
            $path = $this->appConfig->awss3['pathPrefix'] . $signedUrl;
        }
        $this->logWithRequestId("Response (mod_accel_redirect: $path)", LOG_NOTICE);

        $this->response->setHeader($this->appConfig->xsendfile['headerName'], $path);
        $this->response->send();

        if (php_sapi_name() == 'fpm-fcgi') {
            fastcgi_finish_request();
        }

        exit();
    }

    /**
     * @param string      $sendFilePath
     * @param array|null $s3Config
     * @param bool        $withoutHttpScheme
     *
     * @return string
     */
    private function generateSignedDownloadUrl(
        string $sendFilePath,
        ?array $s3Config = null,
        bool $withoutHttpScheme = true
    ): string {
        if (false == $s3Config['enabled']) {
            return $sendFilePath;
        }

        // Instantiate an S3 client.
        if (empty($s3Config['endpoint'])) {
            $s3Client = new S3Client([
                                         'credentials' => new Credentials($s3Config['key'], $s3Config['secret']),
                                         'version'     => 'latest',
                                         'region'      => $s3Config['region'],
                                     ]);
        } else {
            $s3Client = new S3Client([
                                         'credentials' => new Credentials($s3Config['key'], $s3Config['secret']),
                                         'version'     => 'latest',
                                         'region'      => $s3Config['region'],
                                         'endpoint'    => $s3Config['endpoint'],
                                     ]);
        }

        // Creating a pre-signed URL and request
        $cmd = $s3Client->getCommand('GetObject', [
            'Bucket'                     => $s3Config['bucket'],
            'Key'                        => $sendFilePath,
            'ResponseContentDisposition' => 'attachment;%20' . basename($sendFilePath),
        ]);
        $request = $s3Client->createPresignedRequest($cmd, $s3Config['signedUrlExpires']);

        $uri = (string)$request->getUri();

        if (! empty($s3Config['cdn']) && ! empty($s3Config['endpoint'])) {
            $host = preg_replace("(^https?://)", "", $s3Config['cdn']);
            $uri = (string)$request->getUri()->withHost($host);
        }

        if ($withoutHttpScheme) {
            return preg_replace("(^https?://)", "", $uri);
        }

        return $uri;
    }

    private function _s3SendFile(string $sendFilePath, string $filePath, string $fileName, string $fileType, bool $fileSize, bool $attachment, $headeronly, array $appconfig)
    {
        if (($headeronly) or ! $appconfig['enabled']) {
            $this->_sendFile($filePath, $fileName, $fileType, $fileSize, true, $headeronly);
        }
        $signedUrl = $this->generateSignedDownloadUrl($sendFilePath, $appconfig, false);
        $this->logWithRequestId("Response (redirect: $signedUrl)", LOG_NOTICE);

        $this->response->setHeader('Location', $signedUrl);
        $this->response->setStatus(302);
        $this->response->send();

        if (php_sapi_name() == 'fpm-fcgi') {
            fastcgi_finish_request();
        }

        exit();
    }

    /**
     * @param bool $headeronly
     *
     * @throws Flooer_Exception
     * @deprecated
     */
    public function getDownloadfile(bool $headeronly = false) // Deprecated
    {
        // This is alias for GET /files/download
        $this->getDownload($headeronly);
    }

    public function optionsFile()
    {
        $response = $this->response;
        $response->setStatus(200);
        $this->response->send();
        if (php_sapi_name() == 'fpm-fcgi') {
            fastcgi_finish_request();
        }
        exit();
    }

    /**
     * @throws Flooer_Exception
     */
    public function postUpload()
    {
        if (! $this->isValidSignedUrl()) {
            $this->response->setStatus(403);
            throw new Flooer_Exception("Forbidden", LOG_NOTICE);
        }
        // Owner and collection come from the store's upload ticket (signed URL query), not from the form.
        $this->bindSignedParams(['client_id', 'owner_id'], ['collection_id']);
        // Server-side import options are not available to browser uploads.
        if (isset($this->request->local_file_path) || isset($this->request->downloaded_count)) {
            $this->response->setStatus(403);
            throw new Flooer_Exception('Forbidden', LOG_NOTICE);
        }

        $errors = [];
        if (! $this->request->client_id) {
            $errors['client_id'] = 'Required';
        }
        if (! $this->request->owner_id) {
            $errors['owner_id'] = 'Required';
        }
        /*
        if (!isset($_FILES['file'])) {
            $errors['file'] = 'Required';
        }
        else if (!empty($_FILES['file']['error'])) { // 0 = UPLOAD_ERR_OK
            $errors['file'] = $_FILES['file']['error'];
        }
        */
        // for hive files importing (Deprecated) ----------
        if (! isset($_FILES['file']) && ! isset($this->request->local_file_path)) {
            $errors['file'] = 'Required';
        }
        if (isset($_FILES['file']) && ! empty($_FILES['file']['error'])) { // 0 = UPLOAD_ERR_OK
            $errors['file'] = $_FILES['file']['error'];
        }
        // ------------------------------------------------

        if ($errors) {
            $this->response->setStatus(400);
            $this->_setResponseContent('error', ['message' => 'Validation error',
                                                      'errors'  => $errors,]);

            return;
        }

        $file = $this->processFileUpload();

        $this->_setResponseContent('success', ['file' => $file]);
    }

    /**
     * @return bool
     */
    private function isValidSignedUrl(): bool
    {
        $result = false;
        $url = null;
        if (! empty($this->request->client_id)) {
            $clients = parse_ini_file('configs/clients.ini', true);
            $url = $this->getScheme() . '://' . $this->getHost() . $this->request->getUri();
            if (isset($clients[$this->request->client_id]) && (UrlSigner::verifySignedUrl($url, $clients[$this->request->client_id]['secret']))) {
                $result = true;
            }
        }
        $this->logWithRequestId(__METHOD__ . ' - verify signature for $url: ' . ($url ? $url : '(url is empty caused by missing client_id)') . ' :: ' . ($result ? 'true' : 'false'), LOG_NOTICE);

        return $result;
    }

    /**
     * Takes the values the store bound to an upload from the signed URL query (upload ticket).
     *
     * The signature covers the URL only, so form fields cannot be trusted: before this check any
     * logged-in store user could add files to foreign collections (owner_id/collection_id from the form)
     * or replace any active file (id from the form). A form field that differs from the signed value is
     * rejected; an optional key that is not signed must not be sent with a value at all.
     *
     * @param string[] $required keys that must be part of the signed query
     * @param string[] $optional keys that may be part of the signed query
     *
     * @throws Flooer_Exception 403
     */
    private function bindSignedParams(array $required, array $optional = [])
    {
        foreach (array_merge($required, $optional) as $key) {
            $signed = isset($_GET[$key]) ? (string)$_GET[$key] : '';
            $sent = isset($this->request->$key) ? (string)$this->request->$key : '';
            $reason = null;
            if ($signed === '' && in_array($key, $required, true)) {
                $reason = 'required upload parameter missing from the signature';
            } elseif ($sent !== '' && $signed === '') {
                $reason = 'upload parameter not covered by the signature';
            } elseif ($sent !== '' && $sent !== $signed) {
                $reason = 'upload parameter does not match the signed value';
            }
            if ($reason !== null) {
                $this->logWithRequestId(__METHOD__ . ' - ' . $reason . ': ' . $key, LOG_NOTICE);
                $this->response->setStatus(403);
                throw new Flooer_Exception('Forbidden', LOG_NOTICE);
            }
            if ($signed === '') {
                unset($this->request->$key);
            } else {
                $this->request->$key = $signed;
            }
        }
    }

    public function optionsUpload()
    {
        $response = $this->response;
        $response->setStatus(200);
        $this->response->send();
        if (php_sapi_name() == 'fpm-fcgi') {
            fastcgi_finish_request();
        }
        exit();
    }

    /**
     * @throws Flooer_Exception
     */
    public function putUpload()
    {
        if (! $this->isValidSignedUrl()) {
            $this->response->setStatus(403);
            throw new Flooer_Exception("Forbidden", LOG_NOTICE);
        }
        // The file to replace comes from the store's upload ticket (signed URL query), not from the form.
        $this->bindSignedParams(['client_id', 'id']);

        $errors = [];
        if (! empty($_FILES['file']['error'])) { // 0 = UPLOAD_ERR_OK
            $errors['file'] = $_FILES['file']['error'];
        }
        if ($errors) {
            $this->response->setStatus(400);
            $this->_setResponseContent('error', ['message' => 'File upload error',
                                                      'errors'  => $errors,]);

            return;
        }
        $errors = [];
        if (! $this->request->id) {
            $errors['id'] = 'Required';
        }
        if (! $this->request->client_id) {
            $errors['client_id'] = 'Required';
        }
        if ($errors) {
            $this->response->setStatus(400);
            $this->_setResponseContent('error', ['message' => 'Validation error',
                                                      'errors'  => $errors,]);

            return;
        }

        $file = $this->processFileUpdate();

        $this->_setResponseContent('success', ['file' => $file]);
    }

    /**
     * Checks if a given file is a Zynthbox sketch file.
     *
     * @param array  $fileInfo The file information array.
     * @param string $mimetype The file mimetype.
     * @param array  $id3Tags
     *
     * @return bool  Returns true if the file is a Zynthbox sketch file, false otherwise.
     */
    protected function isZynthboxFile(array $fileInfo, string $mimetype, $id3Tags): bool
    {
        if (empty($fileInfo)) {
            return false;
        }
        // We run a few basic tests to determine if it could be a Zynthbox sketch file.
        if (substr($fileInfo['name'], -10) !== "sketch.wav") {
            return false;
        }
        if ($mimetype != "audio/x-wav") {
            return false;
        }
        if (isset($id3Tags['error'])) {
            return false;
        }

        return true;
    }

    protected function addTags(?string $tags, $suggestedTags)
    {
        $addSuggestedTags = $suggestedTags;
        if (is_array($suggestedTags)) {
            $addSuggestedTags = implode(',', $suggestedTags);
        }

        if (empty($tags)) {
            return $addSuggestedTags;
        }

        return rtrim($tags . ',' . $addSuggestedTags, ',');
    }
}
