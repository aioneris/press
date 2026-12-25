<?php

return [
    /*
    | How many newsletter emails go out a minute, at most. Mail services
    | allow only so many requests a second (Resend: 2 by default), and a
    | newsletter to many subscribers would otherwise run into that.
    */
    'per_minute' => (int) env('NEWSLETTER_PER_MINUTE', 100),
];
