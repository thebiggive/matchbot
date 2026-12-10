<?php

namespace MatchBot\Application\Matching;

/**
 * Controls whether we enforce the regular match funds reservation logic - the Reservation case will be used at all or
 * almost all times, we will switch to NoReservation mode if necassary. See
 */
enum ReservationMode
{
    case Reservation;
    case NoReservation;
}
