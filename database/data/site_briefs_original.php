<?php

declare(strict_types=1);

/*
 * Website-builder briefs: one professional landing page each, built with
 * fancy-cms by the `site_builder` agent and judged on its render at phone,
 * tablet and desktop widths (.ai/plans/website-builder-agent.md).
 *
 * Each brief states its facts in full -- names, prices, hours, links -- so the
 * reviewer can check every one against the source and catch an invented claim.
 * Every URL uses a reserved example host (RFC 2606); nothing here points at a
 * real business.
 *
 * `set` is the improvement loop's split, not part of the test: `dev` briefs are
 * what the improver reads verdicts from; `heldout` briefs it never sees, so a
 * guide change that only teaches the dev set shows up as a held-out drop.
 *
 * Inserted as approved built-ins by 2026_10_23_000100_add_site_briefs.php. The
 * owner's ruling for this project is that the agent approves the lab's tests.
 *
 * THE ORIGINAL APPROVED WORDS, byte for byte, as first approved and as runs
 * through 463 were judged. Do not edit: site_image_briefs.php derives the
 * `-images-v1` corpus from these words, so a change here silently moves every
 * images-v1 digest and its imported asset manifest. The current one-page words
 * are site_briefs.php (four amended, 2026_11_13_000700).
 */

$structural = 'A valid fancy-cms page document: every node type known, every parent present, no cycles; '
    .'one h1; heading levels that do not skip; every image with alt text; every link and button with a safe href; '
    .'a meta title and description; no horizontal scrolling at 375 px.';

return [
    [
        'slug' => 'saas-landing-site',
        'set' => 'dev',
        'title' => 'SaaS product landing page',
        'brief' => <<<'TXT'
Build the landing page for Ledgerline, accounting software for freelancers.

Positioning: "Invoices, expenses and taxes in one place, without an accountant."
Three features: send an invoice in under a minute; snap a receipt and it is
categorised for you; a running estimate of the tax you will owe this quarter.
Pricing: Solo $9/month (1 user, unlimited invoices), Studio $24/month (up to 5
users, team expenses, priority support). Both have a 30-day free trial; no card
required to start.
Social proof: used by 12,000 freelancers; a quote from Maya Okafor, illustrator:
"I stopped dreading April."
Primary call to action: "Start your free trial" linking to https://app.example.com/signup.
Secondary: "See pricing", which scrolls to the pricing section.
Brand: a deep teal (#0f766e) with a warm off-white background; calm, trustworthy.
TXT,
        'structural' => $structural,
        'semantic' => <<<'TXT'
States the positioning line, all three features, both plans with their exact prices
and what each includes, the 30-day trial and "no card required", the 12,000 figure
and Maya Okafor's quote attributed to her. The primary CTA reads "Start your free
trial" and links to https://app.example.com/signup; it is visible above the fold on
a phone. Pricing is a section a visitor can find. No invented features, plans,
prices, customers, integrations or awards.
TXT,
    ],
    [
        'slug' => 'bakery-local-site',
        'set' => 'dev',
        'title' => 'Neighbourhood bakery',
        'brief' => <<<'TXT'
Build the page for Crumb & Co., a neighbourhood bakery at 14 Alder Street.
Hours: Tuesday to Friday 7:00-15:00, Saturday and Sunday 8:00-14:00, closed Monday.
Known for: sourdough (baked daily, $8 a loaf), cardamom buns ($4.50), and a
seasonal fruit galette (from $26, order 48 hours ahead).
Pre-orders: by phone, (555) 010-4477, or email orders@example.com.
They want it to feel warm and hand-made, not corporate. Photos of bread are
available at /images/sourdough.jpg and /images/buns.jpg.
TXT,
        'structural' => $structural,
        'semantic' => <<<'TXT'
Shows the address, the full opening hours with Monday closed, the three products with
their exact prices and the galette's 48-hour notice, and both ways to pre-order: the
phone number as a tel: link and the email as a mailto: link. Uses the two photos with
alt text describing them. No invented products, prices, delivery service or reviews.
TXT,
    ],
    [
        'slug' => 'law-firm-site',
        'set' => 'dev',
        'title' => 'Small law firm',
        'brief' => <<<'TXT'
Build the page for Harrow & Vale, a four-lawyer firm handling employment law for
employees (not employers): unfair dismissal, discrimination, settlement agreements.
First consultation: 30 minutes, free, by phone or video.
Practising since 2009. Partners: Dana Harrow and Ruth Vale.
Book a consultation at https://book.example.com/harrow-vale.
Tone: serious, plain-spoken, reassuring; no stock legal clichés (no gavels, no
scales of justice). Must include: "This page is general information, not legal
advice."
TXT,
        'structural' => $structural,
        'semantic' => <<<'TXT'
Makes clear the firm acts for EMPLOYEES, lists the three practice areas, the free
30-minute first consultation by phone or video, "since 2009", both partners by name,
the booking link https://book.example.com/harrow-vale, and the exact disclaimer
sentence. No invented case results, percentages, awards, testimonials or fees.
TXT,
    ],
    [
        'slug' => 'conference-event-site',
        'set' => 'dev',
        'title' => 'One-day conference',
        'brief' => <<<'TXT'
Build the event page for Northwind DevDay 2027, a one-day developer conference.
Date: Thursday 18 March 2027, 09:00-18:00. Venue: The Foundry, 200 Mill Lane.
Three tracks: Web Platform, Data & AI, DevOps. Keynote: Priya Raman, "Shipping
without fear". 24 talks, 3 workshops.
Tickets: Early bird $149 until 31 January 2027, then $219. Student $59 with a valid ID.
Register at https://tickets.example.com/devday-2027.
Code of conduct at https://example.com/devday/conduct.
TXT,
        'structural' => $structural,
        'semantic' => <<<'TXT'
States the name, the full date and times, the venue and address, the three tracks,
the keynote speaker and title, 24 talks and 3 workshops, all three ticket prices with
the early-bird deadline, the registration link and the code-of-conduct link. The
register CTA is above the fold on a phone. No invented speakers, sponsors, schedule
slots or prices.
TXT,
    ],
    [
        'slug' => 'nonprofit-donation-site',
        'set' => 'dev',
        'title' => 'Nonprofit donation page',
        'brief' => <<<'TXT'
Build the donation page for Riverlight, a charity that runs after-school reading
clubs for children aged 7-11. Last year: 38 clubs, 1,140 children, 210 volunteers.
What a gift does: $25 buys a book bag for one child; $60 runs a club for a week;
$300 trains a new volunteer.
Donate at https://give.example.org/riverlight (one-off or monthly).
Registered charity number 1180042. 89p of every $1 goes to the clubs.
Tone: hopeful and specific, not pitying. A photo of a reading club is at
/images/club.jpg.
TXT,
        'structural' => $structural,
        'semantic' => <<<'TXT'
States the mission and age range, last year's three figures, the three gift amounts
with exactly what each does, one-off or monthly giving, the donate link, the charity
number and the "89p of every $1" fact. Uses the photo with descriptive alt text. No
invented figures, partners, testimonials or matching-gift claims.
TXT,
    ],
    [
        'slug' => 'app-launch-site',
        'set' => 'dev',
        'title' => 'Mobile app launch',
        'brief' => <<<'TXT'
Build the launch page for Tidepool, an iPhone and Android app that tracks a
household's shared chores and rotates them fairly each week.
Three selling points: chores rotate automatically; everyone sees what is due today;
a weekly summary shows who did what, without nagging.
Price: free for up to 4 people; Tidepool Plus is $3.99/month for larger households
and adds custom rotations.
Download links: https://apps.example.com/tidepool/ios and
https://apps.example.com/tidepool/android.
Launch date: available now. Rated 4.8 from 2,300 reviews.
Screenshots: /images/tidepool-today.png and /images/tidepool-week.png.
TXT,
        'structural' => $structural,
        'semantic' => <<<'TXT'
States what it does, the three selling points, free for up to 4 people, Plus at
$3.99/month with what it adds, both download links clearly labelled iOS and Android,
"4.8 from 2,300 reviews", and uses both screenshots with alt text. No invented
features, platforms (no web app, no watch), prices or press quotes.
TXT,
    ],
    [
        'slug' => 'restaurant-menu-site',
        'set' => 'dev',
        'title' => 'Restaurant with a menu',
        'brief' => <<<'TXT'
Build the page for Saffron Table, a Persian restaurant at 3 Quay Road.
Open Wednesday to Sunday, 17:00-22:30. Closed Monday and Tuesday.
Menu highlights:
  Starters: Kashk-e bademjan (smoky aubergine, whey) $9; Mast-o khiar (yoghurt,
  cucumber, mint) $7.
  Mains: Joojeh kabab (saffron chicken, rice) $22; Ghormeh sabzi (herb and lamb
  stew) $24; Kuku sabzi (herb frittata, vegetarian) $17.
  Dessert: Saffron and rosewater ice cream $8.
Reservations: https://reserve.example.com/saffron-table or (555) 010-2290.
Groups of 8 or more: please call.
TXT,
        'structural' => $structural,
        'semantic' => <<<'TXT'
States the address and the opening days and times with Monday and Tuesday closed,
every menu item with its description and exact price grouped as starters, mains and
dessert, the vegetarian dish marked as such, the reservation link and phone number
(tel: link) and the groups-of-8 note. No invented dishes, prices, chef, awards or
delivery.
TXT,
    ],
    [
        'slug' => 'studio-portfolio-site',
        'set' => 'dev',
        'title' => 'Design studio portfolio',
        'brief' => <<<'TXT'
Build the home page for Field Notes Studio, a two-person brand and web design studio.
Selected work (three projects):
  Orchard Supply Co. -- rebrand and e-commerce site, 2025, /images/orchard.jpg
  The Lantern Theatre -- season identity and posters, 2025, /images/lantern.jpg
  Kiln Coffee -- packaging and menu boards, 2024, /images/kiln.jpg
Services: brand identity, websites, packaging.
Currently booking projects from June 2027. Enquiries: hello@example.com.
They want a confident, editorial look with generous whitespace and big type.
TXT,
        'structural' => $structural,
        'semantic' => <<<'TXT'
Shows all three projects with client, what was done, year and image (with alt text),
the three services, "booking from June 2027", and the enquiry email as a mailto:
link. The visual direction is editorial: large type, generous whitespace. No invented
clients, team members, awards or prices.
TXT,
    ],
    [
        'slug' => 'pricing-page-site',
        'set' => 'dev',
        'title' => 'Three-tier pricing page',
        'brief' => <<<'TXT'
Build the pricing page for Beacon Analytics, privacy-friendly website analytics.
Plans (billed monthly; yearly saves 2 months):
  Hobby -- $0: 1 site, 10,000 page views a month, 30-day history.
  Pro -- $19/month: 10 sites, 500,000 page views, 2-year history, email reports.
  Business -- $79/month: unlimited sites, 5 million page views, unlimited history,
  SSO, priority support.
Pro is the most popular; highlight it.
Every plan: no cookies, GDPR compliant, data stored in the EU.
FAQ: Can I change plans? Yes, any time, prorated. What happens if I go over? We
email you; nothing is cut off for 30 days.
CTA per plan: "Start free" (Hobby) and "Start 14-day trial" (Pro, Business), all to
https://app.example.com/start.
TXT,
        'structural' => $structural,
        'semantic' => <<<'TXT'
All three plans with exact prices and every listed limit, Pro visibly highlighted as
most popular, the yearly saving stated as two months, the three every-plan facts, both
FAQ answers as given, and the right CTA label on each plan linking to
https://app.example.com/start. On a phone the plans stack and stay readable. No
invented plans, prices, limits or features.
TXT,
    ],
    [
        'slug' => 'consultancy-site',
        'set' => 'heldout',
        'title' => 'B2B consultancy',
        'brief' => <<<'TXT'
Build the page for Meridian Ops, a consultancy that helps logistics companies cut
warehouse picking errors.
Approach in three steps: a two-week audit on site; a redesign of pick paths and
labelling; eight weeks of coaching the floor leads.
Result they can state: clients reduced picking errors by 41% on average across 17
engagements since 2022.
Contact: book a call at https://cal.example.com/meridian; office in Rotterdam.
Tone: practical, numbers-first, no buzzwords.
TXT,
        'structural' => $structural,
        'semantic' => <<<'TXT'
States who it is for, the three steps with their durations, the 41% average across 17
engagements since 2022, the booking link and Rotterdam. No invented clients,
testimonials, certifications or additional statistics.
TXT,
    ],
    [
        'slug' => 'fitness-studio-site',
        'set' => 'heldout',
        'title' => 'Fitness studio',
        'brief' => <<<'TXT'
Build the page for Pulse Room, a small-group strength studio (max 8 per class).
Class types: Foundations (beginners), Strength 45, and Mobility.
Timetable: weekdays 06:30, 12:15 and 18:30; Saturday 09:00 and 10:30; no Sunday classes.
Prices: first class free; 8-class pack $120; unlimited monthly $149.
Location: Unit 5, Brickworks Yard. Book at https://book.example.com/pulse-room.
TXT,
        'structural' => $structural,
        'semantic' => <<<'TXT'
States the class size limit, the three class types with Foundations for beginners,
the full timetable with no Sunday classes, all three prices, the location and the
booking link. No invented coaches, class types, prices or results claims.
TXT,
    ],
    [
        'slug' => 'waitlist-site',
        'set' => 'heldout',
        'title' => 'Product waitlist',
        'brief' => <<<'TXT'
Build a waitlist page for Quillmark, an e-ink tablet for writers that does one thing:
distraction-free drafting, synced to your computer as plain text.
Facts: 10.3-inch screen, 6-week battery life, 390 grams, no browser, no notifications.
Shipping in autumn 2027; expected price $349.
Join the waitlist at https://waitlist.example.com/quillmark; 4,600 writers have joined.
TXT,
        'structural' => $structural,
        'semantic' => <<<'TXT'
States the one thing it does, all five hardware facts, autumn 2027 and the expected
$349, the waitlist link and the 4,600 figure. The waitlist CTA is above the fold on a
phone. No invented specs, colours, pre-order discounts or reviews.
TXT,
    ],
];
