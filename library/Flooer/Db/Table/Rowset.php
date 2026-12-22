<?php

/**
 * Flooer Framework
 *
 * LICENSE: BSD License (2 Clause)
 *
 * @category    Flooer
 * @package     Flooer_Db
 * @subpackage  Table
 * @author      Akira Ohgaki <akiraohgaki@gmail.com>
 * @copyright   Akira Ohgaki
 * @license     https://opensource.org/licenses/BSD-2-Clause  BSD License (2 Clause)
 * @link        https://github.com/akiraohgaki/flooer
 */

/**
 * Usage
 *
 * $rowset = new Flooer_Db_Table_Rowset();
 * $rowset->row = $row;
 */

/**
 * Rowset class of SQL database abstraction layer
 *
 * @category    Flooer
 * @package     Flooer_Db
 * @subpackage  Table
 * @author      Akira Ohgaki <akiraohgaki@gmail.com>
 */
// Columns are set as properties (PDO::FETCH_CLASS).
#[\AllowDynamicProperties]
class Flooer_Db_Table_Rowset
{
}
