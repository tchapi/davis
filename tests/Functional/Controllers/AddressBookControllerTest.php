<?php

namespace App\Tests\Functional;

use App\Constants;
use App\Entity\AddressBook;
use App\Entity\CalendarInstance;
use App\Entity\CalendarObject;
use App\Entity\Card;
use App\Entity\Principal;
use App\Entity\User;
use App\Security\AdminUser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class AddressBookControllerTest extends WebTestCase
{
    use AdminPostTrait;

    private function getUserId($client, string $username): int
    {
        $userRepository = static::getContainer()->get('doctrine.orm.entity_manager')->getRepository(User::class);
        $user = $userRepository->findOneByUsername($username);

        return $user->getId();
    }

    public function testAddressBookIndex(): void
    {
        $user = new AdminUser('admin', 'test');

        $client = static::createClient();
        $client->loginUser($user);

        $userId = $this->getUserId($client, 'test_user');

        $client->request('GET', '/addressbooks/'.$userId);

        $this->assertResponseIsSuccessful();

        $this->assertSelectorExists('nav.navbar');
        $this->assertSelectorTextContains('h1', 'Address books for Test User');
        $this->assertSelectorTextContains('a.btn', '+ New Address Book');
        $this->assertSelectorTextContains('h5', 'default.addressbook.title');
    }

    public function testAddressBookEdit(): void
    {
        $user = new AdminUser('admin', 'test');

        $client = static::createClient();
        $client->loginUser($user);

        $userId = $this->getUserId($client, 'test_user');

        $addressbookRepository = static::getContainer()->get('doctrine.orm.entity_manager')->getRepository(AddressBook::class);
        $addressbook = $addressbookRepository->findOneByDisplayName('default.addressbook.title');

        $client->request('GET', '/addressbooks/'.$userId.'/edit/'.$addressbook->getId());

        $this->assertResponseIsSuccessful();

        $this->assertSelectorTextContains('h1', 'Editing Address Book «default.addressbook.title»');
        $this->assertSelectorTextContains('button#address_book_save', 'Save');

        $client->submitForm('address_book_save');

        $this->assertResponseRedirects('/addressbooks/'.$userId);
        $client->followRedirect();

        $this->assertSelectorTextContains('h5', 'default.addressbook.title');
    }

    public function testAddressBookNew(): void
    {
        $user = new AdminUser('admin', 'test');

        $client = static::createClient();
        $client->loginUser($user);

        $userId = $this->getUserId($client, 'test_user');

        $crawler = $client->request('GET', '/addressbooks/'.$userId.'/new');

        $this->assertResponseIsSuccessful();

        $this->assertSelectorTextContains('h1', 'New Address Book ');
        $this->assertSelectorTextContains('button#address_book_save', 'Save');

        $buttonCrawlerNode = $crawler->selectButton('address_book_save');

        $form = $buttonCrawlerNode->form();
        $client->submit($form, [
            'address_book[uri]' => 'new_test_address_book',
            'address_book[displayName]' => 'New test address book',
            'address_book[description]' => 'new address book',
        ]);

        $this->assertResponseRedirects('/addressbooks/'.$userId);
        $client->followRedirect();

        $this->assertSelectorTextContains('h5', 'default.addressbook.title');
        $this->assertAnySelectorTextContains('h5', 'New test address book');
    }

    /**
     * `uri` and `displayname` are 255-char columns, so an over-long value has to be refused by the
     * form. Without a length constraint it reaches the driver and comes back as a 500.
     */
    public function testAddressBookNewRefusesOverLongValues(): void
    {
        $client = static::createClient();
        $client->loginUser(new AdminUser('admin', 'test'));

        $userId = $this->getUserId($client, 'test_user');

        $crawler = $client->request('GET', '/addressbooks/'.$userId.'/new');
        $form = $crawler->selectButton('address_book_save')->form();

        $client->submit($form, [
            'address_book[uri]' => str_repeat('a', 256),
            'address_book[displayName]' => str_repeat('b', 256),
            'address_book[description]' => 'too long',
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.invalid-feedback, .form-error-message');

        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->assertNull($em->getRepository(AddressBook::class)->findOneBy(['uri' => str_repeat('a', 256)]));
    }

    /**
     * The uri becomes a path segment under `/dav/addressbooks/<user>/`, so it has to be a single
     * segment and nothing else.
     */
    public function testAddressBookNewRefusesAUriThatIsNotOneSegment(): void
    {
        $client = static::createClient();
        $client->loginUser(new AdminUser('admin', 'test'));

        $userId = $this->getUserId($client, 'test_user');
        $em = static::getContainer()->get('doctrine.orm.entity_manager');

        foreach (['../../evil', 'a/b', 'has space', 'dots.and.more', ''] as $uri) {
            $crawler = $client->request('GET', '/addressbooks/'.$userId.'/new');
            $form = $crawler->selectButton('address_book_save')->form();

            $client->submit($form, [
                'address_book[uri]' => $uri,
                'address_book[displayName]' => 'Traversal',
                'address_book[description]' => 'nope',
            ]);

            $this->assertResponseIsSuccessful('"'.$uri.'" should come back as a form error');
            $this->assertSelectorExists('.invalid-feedback, .form-error-message');
            $this->assertNull($em->getRepository(AddressBook::class)->findOneBy(['uri' => $uri]));
        }
    }

    /**
     * Issue #308: saving an address book with an empty description gave a 500. The field is
     * optional, so an empty textarea arrives as null, but setDescription() only took a string.
     */
    public function testAnAddressBookCanBeSavedWithoutADescription(): void
    {
        $client = static::createClient();
        $client->loginUser(new AdminUser('admin', 'test'));

        $userId = $this->getUserId($client, 'test_user');
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $book = $em->getRepository(AddressBook::class)->findOneBy([
            'principalUri' => Principal::PREFIX.'test_user',
            'uri' => 'default',
        ]);

        $crawler = $client->request('GET', '/addressbooks/'.$userId.'/edit/'.$book->getId());
        $form = $crawler->selectButton('address_book_save')->form();

        $client->submit($form, [
            'address_book[uri]' => 'default',
            'address_book[displayName]' => 'Renamed, no description',
            'address_book[description]' => '',
        ]);

        $this->assertResponseRedirects('/addressbooks/'.$userId);

        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $reloaded = $em->getRepository(AddressBook::class)->findOneBy([
            'principalUri' => Principal::PREFIX.'test_user',
            'uri' => 'default',
        ]);
        $this->assertSame('Renamed, no description', $reloaded->getDisplayName());
        $this->assertNull($reloaded->getDescription());
    }

    /**
     * Creating one never failed, because Symfony only calls the setter when the value changes and a
     * new address book starts with no description. This checks the result instead: an empty
     * description is saved as null, not as an empty string.
     */
    public function testAnAddressBookCanBeCreatedWithoutADescription(): void
    {
        $client = static::createClient();
        $client->loginUser(new AdminUser('admin', 'test'));

        $userId = $this->getUserId($client, 'test_user');

        $crawler = $client->request('GET', '/addressbooks/'.$userId.'/new');
        $form = $crawler->selectButton('address_book_save')->form();

        $client->submit($form, [
            'address_book[uri]' => 'no_description',
            'address_book[displayName]' => 'No description',
            'address_book[description]' => '',
        ]);

        $this->assertResponseRedirects('/addressbooks/'.$userId);

        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->assertNull($em->getRepository(AddressBook::class)->findOneBy(['uri' => 'no_description'])->getDescription());
    }

    /**
     * The field is mapped, so `handleRequest()` writes it onto the entity and the flush persists
     * it, both ways round.
     */
    public function testTheBirthdayCalendarFlagIsSaved(): void
    {
        $client = static::createClient();
        $client->loginUser(new AdminUser('admin', 'test'));

        $userId = $this->getUserId($client, 'test_user');
        $em = static::getContainer()->get('doctrine.orm.entity_manager');

        foreach ([true, false] as $included) {
            $book = $em->getRepository(AddressBook::class)->findOneBy([
                'principalUri' => Principal::PREFIX.'test_user',
                'uri' => 'default',
            ]);

            $crawler = $client->request('GET', '/addressbooks/'.$userId.'/edit/'.$book->getId());
            $form = $crawler->selectButton('address_book_save')->form();

            $client->submit($form, [
                'address_book[uri]' => 'default',
                'address_book[displayName]' => 'Default',
                'address_book[includedInBirthdayCalendar]' => $included ? 1 : 0,
            ]);
            $this->assertResponseRedirects('/addressbooks/'.$userId);

            $em = static::getContainer()->get('doctrine.orm.entity_manager');
            $reloaded = $em->getRepository(AddressBook::class)->findOneBy([
                'principalUri' => Principal::PREFIX.'test_user',
                'uri' => 'default',
            ]);
            $this->assertSame($included, $reloaded->isIncludedInBirthdayCalendar());
        }
    }

    private function addBirthdayCard(AddressBook $book): void
    {
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $cardData = "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Birthday Contact\r\nUID:birthday-1\r\nBDAY:19900615\r\nEND:VCARD\r\n";
        $card = (new Card())
            ->setAddressBook($book)
            ->setUri('birthday-contact.vcf')
            ->setCarddata($cardData)
            ->setLastmodified(time())
            ->setSize(strlen($cardData))
            ->setEtag(md5($cardData));
        $em->persist($card);
        $em->flush();
    }

    private function assertBirthdayEventExists(): void
    {
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $instance = $em->getRepository(CalendarInstance::class)->findOneBy([
            'principalUri' => Principal::PREFIX.'test_user',
            'uri' => Constants::BIRTHDAY_CALENDAR_URI,
        ]);
        $this->assertNotNull($instance, 'Birthday calendar instance not found');
        $this->assertNotNull($em->getRepository(CalendarObject::class)->findOneBy([
            'calendar' => $instance->getCalendar(),
            'uri' => 'default-birthday-contact.vcf.ics',
        ]), 'Birthday event not found');
    }

    /**
     * Issue #328: with a contact that has a birthday, saving the address book with the flag on
     * gave a 500, because the birthday service had no calendar backend to write the event with.
     */
    public function testSavingAnAddressBookWithABirthdayAddsItToTheBirthdayCalendar(): void
    {
        $client = static::createClient();
        $client->loginUser(new AdminUser('admin', 'test'));

        $userId = $this->getUserId($client, 'test_user');
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $book = $em->getRepository(AddressBook::class)->findOneBy([
            'principalUri' => Principal::PREFIX.'test_user',
            'uri' => 'default',
        ]);
        $this->addBirthdayCard($book);

        $crawler = $client->request('GET', '/addressbooks/'.$userId.'/edit/'.$book->getId());
        $form = $crawler->selectButton('address_book_save')->form();

        $client->submit($form, [
            'address_book[uri]' => 'default',
            'address_book[displayName]' => 'Default',
            'address_book[includedInBirthdayCalendar]' => 1,
        ]);
        $this->assertResponseRedirects('/addressbooks/'.$userId);

        $this->assertBirthdayEventExists();
    }

    /**
     * Deleting an address book syncs the birthday calendar the same way, so it needs the backend too.
     */
    public function testDeletingAnAddressBookKeepsTheOtherBirthdays(): void
    {
        $client = static::createClient();
        $client->loginUser(new AdminUser('admin', 'test'));

        $userId = $this->getUserId($client, 'test_user');
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $book = $em->getRepository(AddressBook::class)->findOneBy([
            'principalUri' => Principal::PREFIX.'test_user',
            'uri' => 'default',
        ]);
        $book->setIncludedInBirthdayCalendar(true);
        $this->addBirthdayCard($book);

        $other = (new AddressBook())
            ->setPrincipalUri(Principal::PREFIX.'test_user')
            ->setUri('other')
            ->setDisplayName('Other');
        $em->persist($other);
        $em->flush();

        $this->postAdmin($client, '/addressbooks/'.$userId.'/delete/'.$other->getId());
        $this->assertResponseRedirects('/addressbooks/'.$userId);

        $this->assertBirthdayEventExists();
    }

    /**
     * Issue #331: turning the flag off deletes the birthday calendar, which gave a 500 once the
     * calendar had events, as its objects and changes still referenced it.
     */
    public function testExcludingTheLastAddressBookDeletesTheBirthdayCalendarAndItsEvents(): void
    {
        $client = static::createClient();
        $client->loginUser(new AdminUser('admin', 'test'));

        $userId = $this->getUserId($client, 'test_user');
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $book = $em->getRepository(AddressBook::class)->findOneBy([
            'principalUri' => Principal::PREFIX.'test_user',
            'uri' => 'default',
        ]);
        $this->addBirthdayCard($book);

        foreach ([true, false] as $included) {
            $crawler = $client->request('GET', '/addressbooks/'.$userId.'/edit/'.$book->getId());
            $form = $crawler->selectButton('address_book_save')->form();

            $client->submit($form, [
                'address_book[uri]' => 'default',
                'address_book[displayName]' => 'Default',
                'address_book[includedInBirthdayCalendar]' => $included ? 1 : 0,
            ]);
            $this->assertResponseRedirects('/addressbooks/'.$userId);

            if ($included) {
                $this->assertBirthdayEventExists();
            }
        }

        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->assertNull($em->getRepository(CalendarInstance::class)->findOneBy([
            'principalUri' => Principal::PREFIX.'test_user',
            'uri' => Constants::BIRTHDAY_CALENDAR_URI,
        ]), 'The birthday calendar should be gone');
        $this->assertNull($em->getRepository(CalendarObject::class)->findOneBy([
            'uri' => 'default-birthday-contact.vcf.ics',
        ]), 'The birthday event should be gone');
    }

    public function testAddressBookDelete(): void
    {
        $user = new AdminUser('admin', 'test');

        $client = static::createClient();
        $client->loginUser($user);

        $userId = $this->getUserId($client, 'test_user');

        $addressbookRepository = static::getContainer()->get('doctrine.orm.entity_manager')->getRepository(AddressBook::class);
        $addressbook = $addressbookRepository->findOneByDisplayName('default.addressbook.title');

        $this->postAdmin($client, '/addressbooks/'.$userId.'/delete/'.$addressbook->getId());

        $this->assertResponseRedirects('/addressbooks/'.$userId);
        $client->followRedirect();

        $this->assertSelectorTextNotContains('h5', 'default.addressbook.title');
    }

    public function testAddressBookDeleteRejectsGetAndInvalidCsrfToken(): void
    {
        $user = new AdminUser('admin', 'test');

        $client = static::createClient();
        $client->loginUser($user);

        $userId = $this->getUserId($client, 'test_user');

        $addressbookRepository = static::getContainer()->get('doctrine.orm.entity_manager')->getRepository(AddressBook::class);
        $addressbook = $addressbookRepository->findOneByDisplayName('default.addressbook.title');

        $client->request('GET', '/addressbooks/'.$userId.'/delete/'.$addressbook->getId());
        $this->assertResponseStatusCodeSame(405);

        $client->request('POST', '/addressbooks/'.$userId.'/delete/'.$addressbook->getId(), ['_token' => 'not-the-token']);
        $this->assertResponseStatusCodeSame(403);

        $this->assertNotNull($addressbookRepository->find($addressbook->getId()));
    }

    public function testAddressBookActionsOnAnotherUsersBookAre404(): void
    {
        $user = new AdminUser('admin', 'test');

        $client = static::createClient();
        $client->loginUser($user);

        $otherId = $this->getUserId($client, 'test_user2');

        $addressbookRepository = static::getContainer()->get('doctrine.orm.entity_manager')->getRepository(AddressBook::class);
        $addressbook = $addressbookRepository->findOneByDisplayName('default.addressbook.title');

        $client->request('GET', '/addressbooks/'.$otherId.'/edit/'.$addressbook->getId());
        $this->assertResponseStatusCodeSame(404);

        $this->postAdmin($client, '/addressbooks/'.$otherId.'/delete/'.$addressbook->getId());
        $this->assertResponseStatusCodeSame(404);

        $this->assertNotNull($addressbookRepository->find($addressbook->getId()));
    }

    public function testAddressBookNewIgnoresASubmittedOwner(): void
    {
        $user = new AdminUser('admin', 'test');

        $client = static::createClient();
        $client->loginUser($user);

        $userId = $this->getUserId($client, 'test_user');

        $crawler = $client->request('GET', '/addressbooks/'.$userId.'/new');
        $this->assertSelectorNotExists('input[name="address_book[principalUri]"]');

        $form = $crawler->selectButton('address_book_save')->form();
        $values = $form->getPhpValues();
        $values['address_book']['uri'] = 'hijack';
        $values['address_book']['displayName'] = 'Hijack';
        $values['address_book']['principalUri'] = 'principals/test_user2';

        $client->request($form->getMethod(), $form->getUri(), $values);

        $this->assertResponseIsSuccessful();
        $addressbookRepository = static::getContainer()->get('doctrine.orm.entity_manager')->getRepository(AddressBook::class);
        $this->assertNull($addressbookRepository->findOneBy(['uri' => 'hijack']));
    }

    public function testAddressBookWithoutADisplayNameFallsBackToItsUri(): void
    {
        $user = new AdminUser('admin', 'test');

        $client = static::createClient();
        $client->loginUser($user);

        $userId = $this->getUserId($client, 'test_user');

        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $nameless = (new AddressBook())
            ->setPrincipalUri('principals/test_user')
            ->setUri('nameless-book')
            ->setDisplayName(null);
        $em->persist($nameless);
        $em->flush();

        $client->request('GET', '/addressbooks/'.$userId);

        $this->assertResponseIsSuccessful();
        $this->assertAnySelectorTextContains('h5', 'nameless-book');
    }

    public function testAddressBookPagesAreNotReachableAnonymously(): void
    {
        $client = static::createClient();

        foreach (['/addressbooks/1', '/addressbooks/1/new', '/addressbooks/1/edit/1'] as $url) {
            $client->request('GET', $url);

            $this->assertResponseRedirects('/login', null, $url.' must not be public');
        }
    }
}
