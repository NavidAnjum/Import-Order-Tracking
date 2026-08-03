-- phpMyAdmin SQL Dump
-- version 5.2.2
-- https://www.phpmyadmin.net/
--
-- Host: localhost:3306
-- Generation Time: Apr 26, 2026 at 09:35 AM
-- Server version: 8.0.42
-- PHP Version: 8.3.30

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `nttml_it_asset`
--

-- --------------------------------------------------------

--
-- Table structure for table `division_info`
--

CREATE TABLE `division_info` (
  `id` int NOT NULL,
  `division_name` varchar(50) DEFAULT NULL,
  `division_full_name` varchar(100) DEFAULT NULL,
  `division_address` varchar(250) DEFAULT NULL,
  `division_location` varchar(100) DEFAULT NULL,
  `recording_person_id` varchar(30) DEFAULT NULL,
  `recording_person_name` varchar(50) DEFAULT NULL,
  `recording_time` datetime DEFAULT NULL
) ENGINE=MyISAM DEFAULT CHARSET=latin1;

--
-- Dumping data for table `division_info`
--

INSERT INTO `division_info` (`id`, `division_name`, `division_full_name`, `division_address`, `division_location`, `recording_person_id`, `recording_person_name`, `recording_time`) VALUES
(2, 'Gulshan Head Office', 'Gulshan Head Office', 'Floor 13th, Plot No: 03, Block: NW (J, Anabil Tower, Kemal Ataturk Ave, Dhaka 1212', 'Head Office', '458', '8868', '2024-04-24 15:58:26'),
(28, 'NTTML', 'NTTML', '', 'Factory', NULL, NULL, NULL),
(29, 'ZUAL', 'Zaber & Zubair Accessories Limited.', '', 'Factory', NULL, NULL, NULL),
(30, 'NSL', 'Nice Spinning Limited.', '', 'Factory', NULL, NULL, NULL),
(31, 'TFL', 'Talha Fabrics Limited.', '', 'Factory', NULL, NULL, NULL),
(32, 'AFL', 'Artex Fabrics Limited.', 'A-95, Bscic, Tongi, Gazipur - 1710', 'Factory', '40', '5724', '2024-04-25 09:01:03'),
(33, 'AKL', 'Artex Knit Ltd.', 'Pagar, Tongi, Gazipur - 1710', 'Factory', '40', '5724', '2024-04-25 09:00:48'),
(34, 'NFL-1', 'Noman Fabrics Limited. – 1', 'A-118, Bscic, Tongi, Gazipur - 1710', 'Factory', '40', '5724', '2024-04-25 09:01:28'),
(35, 'NFL-2', 'Noman Fabrics Limited. – 2', 'Pagar, Tongi, Gazipur - 1710', 'Factory', '40', '5724', '2024-04-25 09:01:44'),
(36, 'MTML', 'Marium Textile Mills Ltd.', 'B-48, Bscic, Tongi, Gazipur - 1710', 'Factory', '40', '5724', '2024-04-25 09:02:07'),
(37, 'SFL-1', 'Sufia Fabrics Limited. – 1', 'Pagar, Tongi, Gazipur - 1710', 'Factory', '40', '5724', '2024-04-25 09:02:29'),
(22, 'SFL-2', 'Sufia Fabrics Limited. – 2', 'Pagar, Tongi, Gazipur - 1710', 'Factory', '40', '5724', '2024-04-25 09:02:40'),
(19, 'SFL-3', 'Sufia Fabrics Limited. – 3', 'Pagar, Tongi, Gazipur - 1710', 'Factory', '40', '5724', '2024-04-25 09:02:50'),
(42, 'Gulshan Corporate Office', 'Gulshan Corporate Office', 'Floor 13th, Plot No: 03, Block: NW (J, Anabil Tower, Kemal Ataturk Ave, Dhaka 1212	', NULL, '458', '8868', '2024-04-24 16:08:41'),
(47, 'NSYML', 'Nice Synthetic Yarn Mills Ltd.', NULL, NULL, '8365', '8365', '2025-11-03 10:57:15');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `division_info`
--
ALTER TABLE `division_info`
  ADD PRIMARY KEY (`id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `division_info`
--
ALTER TABLE `division_info`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=48;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
