<?php

declare(strict_types=1);

/**
 * Largely inspired by https://github.com/nextcloud/server/blob/master/apps/dav/lib/CalDAV/BirthdayService.php which is licensed in these terms:
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Services;

use App\Constants;
use App\Entity\AddressBook;
use App\Entity\Calendar;
use App\Entity\CalendarChange;
use App\Entity\CalendarInstance;
use App\Entity\CalendarObject;
use App\Entity\Card;
use App\Entity\Principal;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Sabre\CalDAV\Backend\PDO as CalendarBackend;
use Sabre\DAV\Sharing\Plugin as SharingPlugin;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\Document;
use Sabre\VObject\InvalidDataException;
use Sabre\VObject\Property\VCard\DateAndOrTime;
use Sabre\VObject\Reader;

class BirthdayService
{
    private ?CalendarBackend $calendarBackend = null;

    public function __construct(
        private ManagerRegistry $doctrine,
        private Connection $connection,
        private string $birthdayReminderOffset,
    ) {
    }

    /**
     * The sabre/dav backend that calendar objects are written with, so that sync tokens and
     * changes are maintained the same way as for the DAV server.
     *
     * Built on first use, as getting the native connection opens the database connection.
     */
    private function getCalendarBackend(): CalendarBackend
    {
        if (null === $this->calendarBackend) {
            /** @var \PDO $pdo */
            $pdo = $this->connection->getNativeConnection();
            $this->calendarBackend = new CalendarBackend($pdo);
        }

        return $this->calendarBackend;
    }

    public function onCardChanged(int $addressBookId, string $cardUri, string $cardData): void
    {
        $book = $this->doctrine->getRepository(AddressBook::class)->findOneById($addressBookId);

        // The address book is gone when its deletion is what triggered this, and then there is
        // no birthday entry to maintain.
        if (!$book || !$book->isIncludedInBirthdayCalendar()) {
            return;
        }

        $principalUri = $book->getPrincipalUri();
        $calendarInstance = $this->ensureBirthdayCalendarExists($principalUri);

        $this->updateCalendar($cardUri, $cardData, $book, $calendarInstance);
    }

    public function onCardDeleted(int $addressBookId, string $cardUri): void
    {
        $book = $this->doctrine->getRepository(AddressBook::class)->findOneById($addressBookId);

        // Deleting an address book deletes its cards, so this runs for a book that is already
        // gone, with nothing left to remove from the birthday calendar.
        if (!$book || !$book->isIncludedInBirthdayCalendar()) {
            return;
        }

        $principalUri = $book->getPrincipalUri();
        $calendarInstance = $this->ensureBirthdayCalendarExists($principalUri);

        $objectUri = $book->getUri().'-'.$cardUri.'.ics';

        $calendar = $calendarInstance->getCalendar();
        // This is the structure that needs to be passed to the backend methods
        $calendarId = [$calendar->getId(), $calendarInstance->getId()];

        $this->getCalendarBackend()->deleteCalendarObject(
            $calendarId,
            $objectUri
        );
    }

    public function shouldBirthdayCalendarExist(string $principalUri): bool
    {
        $addressbooks = $this->doctrine->getRepository(AddressBook::class)->findByPrincipalUri($principalUri);

        return array_reduce($addressbooks, function ($carry, $addressbook) {
            return $carry || $addressbook->isIncludedInBirthdayCalendar();
        }, false);
    }

    public function ensureBirthdayCalendarExists(string $principalUri): CalendarInstance
    {
        $instance = $this->doctrine->getRepository(CalendarInstance::class)->findOneBy(['principalUri' => $principalUri, 'uri' => Constants::BIRTHDAY_CALENDAR_URI]);

        if ($instance) {
            return $instance;
        }

        $em = $this->doctrine->getManager();

        $calendar = new Calendar();
        $em->persist($calendar);

        $instance = (new CalendarInstance())
                    ->setPrincipalUri($principalUri)
                    ->setDisplayName('🎁 Birthdays')
                    ->setDescription('Birthdays')
                    ->setAccess(SharingPlugin::ACCESS_READ)
                    ->setCalendarOrder(0)
                    ->setCalendar($calendar)
                    ->setTransparent(1)
                    ->setShareInviteStatus(SharingPlugin::INVITE_ACCEPTED)
                    ->setUri(Constants::BIRTHDAY_CALENDAR_URI);

        $em->persist($instance);
        $em->flush();

        return $instance;
    }

    public function deleteBirthdayCalendar(string $principalUri): void
    {
        $instance = $this->doctrine->getRepository(CalendarInstance::class)->findOneBy(['principalUri' => $principalUri, 'uri' => Constants::BIRTHDAY_CALENDAR_URI]);

        if (!$instance) {
            return;
        }

        $em = $this->doctrine->getManager();
        $calendar = $instance->getCalendar();

        // Everything that references the calendar has to go first, or its foreign keys reject
        // the delete. These are queried rather than read from the calendar's collections, as the
        // objects and changes are written by the Sabre backend, behind Doctrine's back.
        foreach ([CalendarObject::class, CalendarChange::class, CalendarInstance::class] as $class) {
            foreach ($this->doctrine->getRepository($class)->findBy(['calendar' => $calendar]) as $entity) {
                $em->remove($entity);
            }
        }

        $em->remove($calendar);
        $em->flush();
    }

    /**
     * @throws InvalidDataException
     */
    public function buildDataFromContact(string $cardData): ?VCalendar
    {
        if (empty($cardData)) {
            return null;
        }

        try {
            $doc = Reader::read($cardData);
            // We're always converting to vCard 4.0 so we can rely on the
            // VCardConverter handling the X-APPLE-OMIT-YEAR property for us.
            if (!$doc instanceof VCard) {
                return null;
            }
            $doc = $doc->convert(Document::VCARD40);
        } catch (\Exception $e) {
            return null;
        }

        if (!isset($doc->BDAY) || !isset($doc->FN)) {
            return null;
        }

        $birthday = $doc->BDAY;
        if (!(string) $birthday) {
            return null;
        }

        // Skip if the BDAY property is not of the right type.
        if (!$birthday instanceof DateAndOrTime) {
            return null;
        }

        // Skip if we can't parse the BDAY value.
        try {
            $dateParts = DateTimeParser::parseVCardDateTime($birthday->getValue());
        } catch (InvalidDataException $e) {
            return null;
        }

        if (null !== $dateParts['year']) {
            $parameters = $birthday->parameters();
            $omitYear = (isset($parameters['X-APPLE-OMIT-YEAR']) && $parameters['X-APPLE-OMIT-YEAR'] === $dateParts['year']);
            // 'X-APPLE-OMIT-YEAR' is not always present, at least iOS 12.4 uses the hard coded date of 1604 (the start of the gregorian calendar) when the year is unknown
            if ($omitYear || 1604 === (int) $dateParts['year']) {
                $dateParts['year'] = null;
            }
        }

        $originalYear = null;
        if (null !== $dateParts['year']) {
            $originalYear = (int) $dateParts['year'];
        }

        try {
            $date = $birthday->getDateTime();
        } catch (\Exception $e) {
            return null;
        }

        $summary = '🎂 '.$doc->FN->getValue().($originalYear ? (' ('.$originalYear.')') : '');

        $vCal = new VCalendar();
        $vCal->VERSION = '2.0';
        $vCal->PRODID = '-//IDN davis//Birthday calendar//EN';
        $vEvent = $vCal->createComponent('VEVENT');
        $vEvent->add('DTSTART');
        $vEvent->DTSTART->setDateTime(
            $date
        );
        $vEvent->DTSTART['VALUE'] = 'DATE';
        $vEvent->add('DTEND');

        $dtEndDate = (new \DateTime())->setTimestamp($date->getTimeStamp());
        $dtEndDate->add(new \DateInterval('P1D'));
        $vEvent->DTEND->setDateTime(
            $dtEndDate
        );

        $vEvent->DTEND['VALUE'] = 'DATE';
        $vEvent->{'UID'} = $doc->UID;

        $leapDay = (2 === (int) $dateParts['month']
                && 29 === (int) $dateParts['date']);

        if ($leapDay) {
            /* Sabre\VObject supports BYMONTHDAY only if BYMONTH
             * is also set */
            $vEvent->{'RRULE'} = 'FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=-1';
        } else {
            $vEvent->{'RRULE'} = 'FREQ=YEARLY';
        }

        $vEvent->{'SUMMARY'} = $summary;
        $vEvent->{'TRANSP'} = 'TRANSPARENT';

        // Set a reminder, if needed
        if ('false' !== strtolower($this->birthdayReminderOffset)) {
            $alarm = $vCal->createComponent('VALARM');
            $alarm->add($vCal->createProperty('TRIGGER', $this->birthdayReminderOffset, ['VALUE' => 'DURATION']));
            $alarm->add($vCal->createProperty('ACTION', 'DISPLAY'));
            $alarm->add($vCal->createProperty('DESCRIPTION', $vEvent->{'SUMMARY'}));
            $vEvent->add($alarm);
        }

        $vCal->add($vEvent);

        return $vCal;
    }

    public function resetForPrincipal(string $principal): void
    {
        $calendarInstance = $this->doctrine->getRepository(CalendarInstance::class)->findOneBy(['principalUri' => $principal, 'uri' => Constants::BIRTHDAY_CALENDAR_URI]);

        if (!$calendarInstance) {
            return; // The user's birthday calendar doesn't exist, no need to purge it
        }

        $calendarObjects = $this->doctrine->getRepository(CalendarObject::class)->findByCalendar($calendarInstance->getCalendar());
        $em = $this->doctrine->getManager();

        foreach ($calendarObjects as $calendarObject) {
            $em->remove($calendarObject);
        }

        $em->flush();
    }

    public function syncUser(string $username): void
    {
        $this->syncPrincipal(Principal::PREFIX.$username);
    }

    public function syncPrincipal(string $principal): void
    {
        if (!$this->shouldBirthdayCalendarExist($principal)) {
            $this->deleteBirthdayCalendar($principal);

            return;
        }

        $calendarInstance = $this->ensureBirthdayCalendarExists($principal);

        // Reset the calendar
        $this->resetForPrincipal($principal);

        // Get all address books that should be included and iterate
        $addressbooks = $this->doctrine->getRepository(AddressBook::class)->findBy(['principalUri' => $principal, 'includedInBirthdayCalendar' => true]);
        foreach ($addressbooks as $book) {
            $cards = $this->doctrine->getRepository(Card::class)->findByAddressBook($book);

            foreach ($cards as $card) {
                // Not onCardChanged(): it would look the address book and the birthday calendar up
                // again for every card, and we already have both.
                $this->updateCalendar($card->getUri(), $card->getCardData(), $book, $calendarInstance);
            }
        }
    }

    public function birthdayEventChanged(string $existingCalendarData, VCalendar $newCalendarData): bool
    {
        try {
            $existingBirthday = Reader::read($existingCalendarData);
        } catch (\Exception $ex) {
            return true;
        }

        return
            $newCalendarData->VEVENT->DTSTART->getValue() !== $existingBirthday->VEVENT->DTSTART->getValue()
            || $newCalendarData->VEVENT->SUMMARY->getValue() !== $existingBirthday->VEVENT->SUMMARY->getValue()
        ;
    }

    /**
     * @throws InvalidDataException
     */
    private function updateCalendar(string $cardUri, string $cardData, AddressBook $book, CalendarInstance $calendarInstance): void
    {
        $objectUid = $book->getUri().'-'.$cardUri;
        $objectUri = $objectUid.'.ics';
        $calendarData = $this->buildDataFromContact($cardData);

        $calendar = $calendarInstance->getCalendar();
        // This is the structure that needs to be passed to the backend methods
        $calendarId = [$calendar->getId(), $calendarInstance->getId()];

        $existing = $this->doctrine->getRepository(CalendarObject::class)->findOneBy(['calendar' => $calendar, 'uri' => $objectUri]);

        if (null === $calendarData) {
            if (null !== $existing) {
                $this->getCalendarBackend()->deleteCalendarObject(
                    [$calendar->getId(), $calendarInstance->getId()],
                    $objectUri
                );
            }
        } else {
            if (null === $existing) {
                $this->getCalendarBackend()->createCalendarObject(
                    [$calendar->getId(), $calendarInstance->getId()],
                    $objectUri,
                    $calendarData->serialize()
                );
            } else {
                if ($this->birthdayEventChanged($existing->getCalendarData(), $calendarData)) {
                    $this->getCalendarBackend()->updateCalendarObject(
                        [$calendar->getId(), $calendarInstance->getId()],
                        $objectUri,
                        $calendarData->serialize()
                    );
                }
            }
        }
    }
}
