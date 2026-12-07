<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Bacula\Job;
use App\Entity\Bacula\Repository\JobRepository;
use App\Libs\Config;
use Core\Db\DBPagination;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class BackupHealthFilterTest extends TestCase
{
    private ?EntityManager $entityManager = null;

    protected function tearDown(): void
    {
        if ($this->entityManager !== null) {
            $this->entityManager->getConnection()->close();
            $this->entityManager->close();
        }
        parent::tearDown();
    }

    private function repository(): JobRepository
    {
        $config = ORMSetup::createAttributeMetadataConfiguration(
            [__DIR__ . '/../application/Entity/Bacula'],
            true
        );
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->entityManager = new EntityManager($connection, $config);

        // Only columns used by the scalar queries under test are required.
        $connection->executeStatement(
            'CREATE TABLE Job (
                JobId INTEGER PRIMARY KEY,
                Type TEXT NOT NULL,
                JobStatus TEXT NOT NULL,
                Level TEXT NOT NULL,
                JobBytes BIGINT,
                JobFiles INTEGER NOT NULL,
                ClientId INTEGER NOT NULL,
                PoolId INTEGER NOT NULL,
                EndTime TEXT
            )'
        );
        $fixtures = [
            [1, 'B', 'T', 'F', 0, 0],
            [2, 'B', 'T', 'I', 0, 0],
            [3, 'B', 'T', 'D', 0, 0],
            [4, 'B', 'T', 'F', 0, 1],
            [5, 'B', 'T', 'F', 1, 0],
            [6, 'B', 'T', 'F', 4294967296, 2],
            [7, 'B', 'f', 'F', 0, 0],
            [8, 'B', 'E', 'F', 0, 0],
            [9, 'B', 'e', 'I', 0, 0],
            [10, 'B', 'R', 'F', 0, 0],
            [11, 'B', 'A', 'F', 0, 0],
            [12, 'D', 'T', '', 0, 0],
            [13, 'R', 'T', 'F', 0, 0],
            [14, 'C', 'T', 'F', 0, 0],
            [15, 'V', 'T', 'V', 0, 0],
            [16, 'B', 'T', 'F', null, 0],
            [17, 'B', 'T', 'F', -1, 0],
            [18, 'B', 'T', 'F', 0, 2],
            [19, 'B', 'T', 'X', 0, 0],
            [20, 'B', 'C', 'F', 0, 0],
            [21, 'M', 'T', 'F', 0, 0],
            [22, 'g', 'T', 'F', 0, 0],
        ];
        foreach ($fixtures as [$id, $type, $status, $level, $bytes, $files]) {
            $connection->insert('Job', [
                'JobId' => $id,
                'Type' => $type,
                'JobStatus' => $status,
                'Level' => $level,
                'JobBytes' => $bytes,
                'JobFiles' => $files,
                'ClientId' => $id === 18 ? 2 : 1,
                'PoolId' => $id === 18 ? 2 : 1,
                'EndTime' => $id === 18 ? '2026-01-03 12:00:00' : '2026-01-01 12:00:00',
            ]);
        }

        return $this->entityManager->getRepository(Job::class);
    }

    public function testOnlyNormallyTerminatedZeroByteBackupsMatch(): void
    {
        $repository = $this->repository();
        $query = $repository->createQueryBuilder('j')->select('j.id')->orderBy('j.id', 'ASC');
        $repository->applyZeroByteBackupFilter($query);

        self::assertSame([1, 2, 3, 4, 18, 19], array_map('intval', $query->getQuery()->getSingleColumnResult()));
    }

    public function testExistingLevelClientPoolAndDateFiltersArePreserved(): void
    {
        $repository = $this->repository();
        $query = $repository->createQueryBuilder('j')
            ->select('j.id')
            ->andWhere('j.level = :job_level')
            ->andWhere('j.clientid = :clientid')
            ->andWhere('j.poolid = :pool_id')
            ->andWhere('j.endtime >= :start_time')
            ->setParameter('job_level', 'F')
            ->setParameter('clientid', 2)
            ->setParameter('pool_id', 2)
            ->setParameter('start_time', new \DateTime('2026-01-02 00:00:00'), Types::DATETIME_MUTABLE);
        $repository->applyZeroByteBackupFilter($query);

        self::assertSame([18], array_map('intval', $query->getQuery()->getSingleColumnResult()));
    }

    public function testFilteringPrecedesCountingAndPageLimits(): void
    {
        $repository = $this->repository();
        $query = $repository->createQueryBuilder('j')->select('j.id')->orderBy('j.id', 'ASC');
        $repository->applyZeroByteBackupFilter($query);

        $count = clone $query;
        $count->select('COUNT(j.id)')->resetDQLPart('orderBy');
        self::assertSame(6, (int) $count->getQuery()->getSingleScalarResult());

        $query->setFirstResult(2)->setMaxResults(2);
        self::assertSame([3, 4], array_map('intval', $query->getQuery()->getSingleColumnResult()));
    }

    public function testFilterParameterIsPreservedInPagination(): void
    {
        $request = (new ServerRequest('POST', '/jobs'))->withParsedBody([
            'filter_backup_health' => 'zero_bytes',
            'filter_joblevel' => 'F',
        ]);
        $pagination = new DBPagination($request, new Config(['rows_per_page' => 2]));

        self::assertStringContainsString('&filter_backup_health=zero_bytes', $pagination->getParams());
        self::assertStringContainsString('&filter_joblevel=F', $pagination->getParams());
    }

    /**
     * @dataProvider filterValues
     */
    public function testActualJobsTemplateShowsAndRetainsFilter(string $value): void
    {
        $loader = new ChainLoader([
            new ArrayLoader([
                'layouts/default.html.twig' => '{% block title %}{% endblock %}{% block body %}{% endblock %}',
                'partials/_page_header.html.twig' => '',
                'partials/pagination.html.twig' => '',
            ]),
            new FilesystemLoader(__DIR__ . '/../application/views/templates'),
        ]);
        $twig = new Environment($loader, ['autoescape' => 'html']);
        $twig->addFilter(new TwigFilter('trans', static fn (string $text): string => $text));
        $twig->addFunction(new TwigFunction('base_path', static fn (): string => ''));
        $twig->addFunction(new TwigFunction('url_for', static fn (string $route): string => '/' . $route));
        $twig->addFunction(new TwigFunction('transform_bytes', static fn (int $bytes): string => (string) $bytes));

        $html = $twig->render('pages/jobs.html.twig', [
            'filter_backup_health' => $value,
            'last_jobs' => [],
        ]);

        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET));
        $xpath = new \DOMXPath($document);
        $select = '//select[@name="filter_backup_health"]';
        self::assertCount(1, $xpath->query($select));
        self::assertCount(2, $xpath->query($select . '/option'));
        self::assertSame($value, $xpath->evaluate('string(' . $select . '/option[@selected]/@value)'));
        self::assertCount(1, $xpath->query($select . '/option[@selected]'));
        self::assertStringContainsString('not necessarily a failed backup', $html);
    }

    public function filterValues(): array
    {
        return [
            'default' => [''],
            'zero bytes' => ['zero_bytes'],
        ];
    }
}
