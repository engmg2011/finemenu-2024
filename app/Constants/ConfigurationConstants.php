<?php

namespace App\Constants;

class ConfigurationConstants
{
    const TIMEZONE = "timezone" ;
    const RESERVATIONS_MARGIN = "RESERVATIONS_MARGIN" ;
    const ALLOW_RESERVATION_MARGIN = "ALLOW_RESERVATION_MARGIN" ;
    const CHECK_IN_AT = "check_in_at" ; // e.g. "14:00"
    const CHECK_OUT_AT = "check_out_at" ;
    const IS_24_MODE = "is24Mode" ;
    const HOTEL_WEEKEND_NIGHTS = "HOTEL_WEEKEND_NIGHTS" ; // days of week, 0 = Sunday, e.g. "4,5"

    const QR_ONESIGNAL_APP_ID = 'QR_ONESIGNAL_APP_ID';
    const QR_ONESIGNAL_REST_API_KEY = 'QR_ONESIGNAL_REST_API_KEY';
    const QR_ONESIGNAL_USER_AUTH_KEY = 'QR_ONESIGNAL_USER_AUTH_KEY';

    const ORDERS_ONESIGNAL_APP_ID = 'ORDERS_ONESIGNAL_APP_ID';
    const ORDERS_ONESIGNAL_REST_API_KEY = 'ORDERS_ONESIGNAL_REST_API_KEY';
    const ORDERS_ONESIGNAL_USER_AUTH_KEY = 'ORDERS_ONESIGNAL_USER_AUTH_KEY';



}
