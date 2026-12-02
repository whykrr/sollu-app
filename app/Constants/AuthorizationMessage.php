<?php

namespace App\Constants;

class AuthorizationMessage
{
    public const CANT_ACCESS_PAGE = 'Anda tidak ada akses untuk halaman ini';

    public const CANT_ACCESS_DATA = 'Anda tidak dapat mengakses data ini!';

    public const CANT_EDIT_DATA = 'Anda tidak ada akses untuk mengubah data ini!';

    public const CANT_DELETE_DATA = 'Anda tidak ada akses untuk menghapus data ini!';

    public const EDIT_DATA_NOT_ALLOWED = 'Anda tidak diperbolehkan mengubah data ini!';

    public const DELETE_DATA_NOT_ALLOWED = 'Anda tidak diperbolehkan menghapus data ini!';

    public const IMPERSONATE_INVALID = 'Tautan impersonasi tidak valid atau telah kedaluwarsa!';

    public const EMAIL_UNVERIFIED = 'Alamat email Anda belum diverifikasi.';

    public const EMAIL_VERIFICATION_INVALID = 'Tautan verifikasi email tidak valid atau telah kedaluwarsa.';
}
