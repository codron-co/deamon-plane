<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Content of the bank receipt of one request, base64. Kept in the database because only
 * storage/app/public and storage/app/backups outlive a deploy of the Plane container,
 * and the first of them is served to everybody.
 *
 * @property string $site_package_request_id
 * @property string $content
 */
class SitePackageRequestReceipt extends Model
{
    protected $primaryKey = 'site_package_request_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['site_package_request_id', 'content'];

    /** Never in an array, a log or an answer by accident. */
    protected $hidden = ['content'];
}
