<?php

return [
    // How many days ahead players can book a court from the app.
    'max_days_ahead' => (int) env('VENUES_MAX_DAYS_AHEAD', 30),

    // Upcoming unpaid app bookings one player may hold, so nobody can block a venue.
    'max_open_bookings' => (int) env('VENUES_MAX_OPEN_BOOKINGS', 5),
];
